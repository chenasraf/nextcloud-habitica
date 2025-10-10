<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Service;

use OCA\Habitica\AppInfo\Application;
use OCP\Calendar\Exceptions\CalendarException;
use OCP\Calendar\ICreateFromString;
use OCP\Calendar\IManager as ICalendarManager;
use OCP\Constants;
use OCP\IAppConfig;
use OCP\Security\ICrypto;
use Psr\Log\LoggerInterface;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Reader;

class HabiticaService {
	public const BASE_URL = 'https://habitica.com/api/v3/';
	// Unique client identifier for this Nextcloud integration
	public const CLIENT_ID = 'a1b2c3d4-e5f6-47a8-b9c0-d1e2f3a4b5c6';

	public function __construct(
		private LoggerInterface $logger,
		private IAppConfig $config,
		private ICalendarManager $calendarManager,
		private ICrypto $crypto,
	) {
		//
	}

	/**
	 * @return array|mixed
	 */
	public function sendRequest(string $userId, string $method, string $endpoint, mixed $data = null): array {
		$apiUrl = self::BASE_URL . $endpoint;
		$habiticaUserId = $this->config->getValueString(Application::APP_ID, 'user_id-' . $userId);
		$habiticaApiKeyEncrypted = $this->config->getValueString(Application::APP_ID, 'api_key-' . $userId);

		// Decrypt the API key
		$habiticaApiKey = '';
		if ($habiticaApiKeyEncrypted !== '') {
			try {
				$habiticaApiKey = $this->crypto->decrypt($habiticaApiKeyEncrypted);
			} catch (\Exception $e) {
				$this->logger->error('Failed to decrypt Habitica API key', [
					'userId' => $userId,
					'error' => $e->getMessage(),
				]);
				return [];
			}
		}

		$headers = [
			'x-api-user: ' . $habiticaUserId,
			'x-api-key: ' . $habiticaApiKey,
			'x-client: ' . self::CLIENT_ID . '-nextcloud-habitica',
		];

		// Only add Content-Type for POST/PUT/PATCH requests
		if (in_array(strtoupper($method), ['POST', 'PUT', 'PATCH'])) {
			$headers[] = 'Content-Type: application/json';
		}

		$options = [
			'http' => [
				'header' => implode("\r\n", $headers),
				'method' => strtoupper($method),
				'ignore_errors' => true, // Get response even on error status codes
				'content' => $data != null ? json_encode($data) : null,
			],
		];
		$context = stream_context_create($options);
		$this->logger->info('Sending request to Habitica API', ['userId' => $userId, 'endpoint' => $endpoint, 'method' => $method, 'data' => $data]);

		$result = file_get_contents($apiUrl, false, $context);

		if ($result === false) {
			$this->logger->error('Error sending request to Habitica API', ['userId' => $userId, 'endpoint' => $endpoint]);
			return [];
		}

		// Check HTTP response code
		// Note: $http_response_header is a PHP magic variable created by file_get_contents()
		$httpCode = 200;
		$responseHeaders = $http_response_header ?? [];
		foreach ($responseHeaders as $header) {
			if (preg_match('/^HTTP\/\d\.\d\s+(\d+)/', $header, $matches)) {
				$httpCode = (int)$matches[1];
				break;
			}
		}

		$decoded = json_decode($result, true);

		// Log error responses
		if ($httpCode >= 400) {
			$this->logger->error('Habitica API returned error', [
				'userId' => $userId,
				'endpoint' => $endpoint,
				'method' => $method,
				'httpCode' => $httpCode,
				'response' => $decoded,
				'rawResponse' => $result,
			]);
		}

		return $decoded ?? [];
	}

	/**
	 * Return all VTODOs for a user in a given time range (or open-ended).
	 *
	 * @return list<array{
	 *   uri: string,
	 *   etag: string|null,
	 *   ics: string,
	 *   uid: string|null,
	 *   isCompleted: bool,
	 *   summary: string|null,
	 *   due: ?\DateTimeImmutable,
	 * }>
	 */
	public function listUserTasks(string $uid,
		?\DateTimeImmutable $from = null,
		?\DateTimeImmutable $to = null): array {
		$principal = 'principals/users/' . $uid;

		// Build a calendar search for that principal
		$q = $this->calendarManager->newQuery($principal);

		// Optional time window (some tasks may not have DTSTART; many have DUE)
		if ($from) {
			$q->setTimerangeStart($from);
		}
		if ($to) {
			$q->setTimerangeEnd($to);
		}

		// Execute: returns calendar objects (events, tasks, etc.)
		$objects = $this->calendarManager->searchForPrincipal($q);

		$tasks = [];
		foreach ($objects as $obj) {
			// Handle both array and object responses
			if (is_array($obj)) {
				// Skip if not a VTODO
				if (!isset($obj['type']) || $obj['type'] !== 'VTODO') {
					continue;
				}

				// Extract properties from the array structure
				$summary = null;
				$status = '';
				$due = null;
				$vtodoUid = null;

				if (isset($obj['objects']) && is_array($obj['objects'])) {
					foreach ($obj['objects'] as $vtodoData) {
						if (isset($vtodoData['SUMMARY'])) {
							$summary = is_array($vtodoData['SUMMARY']) ? $vtodoData['SUMMARY'][0] : $vtodoData['SUMMARY'];
						}
						if (isset($vtodoData['STATUS'])) {
							$status = is_array($vtodoData['STATUS']) ? $vtodoData['STATUS'][0] : $vtodoData['STATUS'];
						}
						if (isset($vtodoData['UID'])) {
							$vtodoUid = is_array($vtodoData['UID']) ? $vtodoData['UID'][0] : $vtodoData['UID'];
						}
						if (isset($vtodoData['DUE'])) {
							$dueValue = is_array($vtodoData['DUE']) ? $vtodoData['DUE'][0] : $vtodoData['DUE'];
							if ($dueValue instanceof \DateTimeInterface) {
								$due = \DateTimeImmutable::createFromInterface($dueValue);
							} elseif (is_string($dueValue)) {
								try {
									$due = new \DateTimeImmutable($dueValue);
								} catch (\Exception $e) {
									$this->logger->warning('Failed to parse due date', ['due' => $dueValue]);
								}
							}
						}
					}
				}

				$tasks[] = [
					'uri' => $obj['uri'] ?? '',
					'etag' => null, // Array format doesn't provide etag
					'ics' => '', // We don't have ICS in array format
					'uid' => $vtodoUid,
					'isCompleted' => strtoupper($status) === 'COMPLETED',
					'summary' => $summary,
					'due' => $due,
				];
			} else {
				// Handle object response (legacy support)
				$ics = null;
				if (method_exists($obj, 'getIcs')) {
					$ics = $obj->getIcs();
				} elseif (method_exists($obj, 'getVObject')) {
					$v = $obj->getVObject();
					$ics = $v->serialize();
				} elseif (method_exists($obj, 'getCalendarData')) {
					$ics = $obj->getCalendarData();
				}

				if (!$ics) {
					continue;
				}

				// Parse and filter to VTODO
				$vcal = Reader::read($ics);
				foreach ($vcal->select('VTODO') as $vtodo) {
					$summary = (string)($vtodo->SUMMARY ?? '');
					$status = strtoupper((string)($vtodo->STATUS ?? ''));
					$due = isset($vtodo->DUE) ? new \DateTimeImmutable((string)$vtodo->DUE) : null;
					$vtodoUid = (string)($vtodo->UID ?? '');

					$tasks[] = [
						'uri' => method_exists($obj, 'getUri') ? $obj->getUri() : '',
						'etag' => method_exists($obj, 'getEtag') ? $obj->getEtag() : null,
						'ics' => $ics,
						'uid' => $vtodoUid !== '' ? $vtodoUid : null,
						'isCompleted' => ($status === 'COMPLETED'),
						'summary' => $summary !== '' ? $summary : null,
						'due' => $due,
					];
				}
			}
		}

		return $tasks;
	}

	/**
	 * Get all tasks from Habitica for a user.
	 *
	 * @param string $userId The Nextcloud user ID
	 * @param string $type Task type filter (todos, habits, dailys, rewards, completedTodos). Default: todos
	 * @return array Array of Habitica tasks
	 */
	public function getHabiticaTasks(string $userId, string $type = 'todos'): array {
		try {
			$response = $this->sendRequest($userId, 'GET', "tasks/user?type={$type}");

			if (isset($response['success']) && $response['success'] === true && isset($response['data'])) {
				return $response['data'];
			}

			$this->logger->warning('Failed to fetch Habitica tasks', [
				'userId' => $userId,
				'type' => $type,
				'response' => $response,
			]);
			return [];
		} catch (\Exception $e) {
			$this->logger->error('Exception while fetching Habitica tasks', [
				'userId' => $userId,
				'error' => $e->getMessage(),
			]);
			return [];
		}
	}

	/**
	 * Generate a valid Habitica alias from a CalDAV URI.
	 * Aliases must be unique and only contain dashes, underscores, and alphanumeric characters.
	 *
	 * @param string $uri CalDAV task URI
	 * @return string Valid Habitica alias
	 */
	private function generateAliasFromUri(string $uri): string {
		// Use MD5 hash to create a unique, valid identifier
		$hash = md5($uri);
		return 'nc_caldav_' . $hash;
	}

	/**
	 * Build lookup maps for existing Habitica tasks to detect duplicates.
	 *
	 * @param array $habiticaTasks Array of Habitica tasks
	 * @return array{byUri: array, byText: array}
	 */
	private function buildTaskLookupMaps(array $habiticaTasks): array {
		$byUri = [];
		$byText = [];

		foreach ($habiticaTasks as $habiticaTask) {
			// Index by CalDAV URI from alias
			if (isset($habiticaTask['alias']) && str_starts_with($habiticaTask['alias'], 'nc_caldav_')) {
				// Store the task indexed by its alias for quick lookup
				$byUri[$habiticaTask['alias']] = $habiticaTask;
			}

			// Index by task text as fallback
			if (isset($habiticaTask['text'])) {
				$byText[$habiticaTask['text']] = $habiticaTask;
			}
		}

		return ['byUri' => $byUri, 'byText' => $byText];
	}

	/**
	 * Find an existing Habitica task matching the CalDAV task.
	 *
	 * @param array $caldavTask CalDAV task to match
	 * @param array $lookupMaps Lookup maps from buildTaskLookupMaps()
	 * @return array|null Existing Habitica task or null if not found
	 */
	private function findExistingHabiticaTask(array $caldavTask, array $lookupMaps): ?array {
		// Try matching by alias (generated from URI) first (most reliable)
		$alias = $this->generateAliasFromUri($caldavTask['uri']);
		if (isset($lookupMaps['byUri'][$alias])) {
			return $lookupMaps['byUri'][$alias];
		}

		// Fall back to matching by text
		if (isset($lookupMaps['byText'][$caldavTask['summary']])) {
			return $lookupMaps['byText'][$caldavTask['summary']];
		}

		return null;
	}

	/**
	 * Build Habitica task payload from CalDAV task.
	 *
	 * @param array $caldavTask CalDAV task data
	 * @return array Habitica task payload
	 */
	private function buildHabiticaTaskPayload(array $caldavTask): array {
		$payload = [
			'text' => $caldavTask['summary'],
			'type' => 'todo',
			// Priority: 0.1=Trivial, 1=Easy, 1.5=Medium, 2=Hard
			'priority' => 1.5,
			// Use alias field to store CalDAV URI reference for integration
			'alias' => $this->generateAliasFromUri($caldavTask['uri']),
		];

		// Add due date if available (Habitica expects ISO 8601 date string)
		if ($caldavTask['due'] !== null) {
			// Use ISO 8601 format: YYYY-MM-DDTHH:MM:SS.MMMZ
			$payload['date'] = $caldavTask['due']->format('Y-m-d\TH:i:s.000\Z');
		}

		return $payload;
	}

	/**
	 * Create a task in Habitica.
	 *
	 * @param string $userId Nextcloud user ID
	 * @param array $caldavTask CalDAV task data
	 * @param array $habiticaPayload Habitica task payload
	 * @return array Result with success, habitica_id, and error fields
	 */
	private function createTaskInHabitica(string $userId, array $caldavTask, array $habiticaPayload): array {
		try {
			$response = $this->sendRequest($userId, 'POST', 'tasks/user', $habiticaPayload);

			if (isset($response['success']) && $response['success'] === true) {
				$habiticaId = $response['data']['id'] ?? null;
				$this->logger->info('Created task in Habitica', [
					'userId' => $userId,
					'summary' => $caldavTask['summary'],
					'habitica_id' => $habiticaId,
				]);

				return [
					'task' => $caldavTask,
					'success' => true,
					'habitica_id' => $habiticaId,
					'error' => null,
				];
			} else {
				$error = $response['message'] ?? 'Unknown error from Habitica API';
				$this->logger->warning('Failed to create task in Habitica', [
					'userId' => $userId,
					'summary' => $caldavTask['summary'],
					'response' => $response,
				]);

				return [
					'task' => $caldavTask,
					'success' => false,
					'habitica_id' => null,
					'error' => $error,
				];
			}
		} catch (\Exception $e) {
			$this->logger->error('Exception while creating task in Habitica', [
				'userId' => $userId,
				'summary' => $caldavTask['summary'],
				'error' => $e->getMessage(),
			]);

			return [
				'task' => $caldavTask,
				'success' => false,
				'habitica_id' => null,
				'error' => $e->getMessage(),
			];
		}
	}

	/**
	 * Sync CalDAV tasks to Habitica by creating them as todos.
	 *
	 * @param string $userId The Nextcloud user ID
	 * @param array|null $tasks Optional array of tasks from listUserTasks(). If null, will fetch tasks automatically.
	 * @return array{
	 *   created: int,
	 *   failed: int,
	 *   skipped: int,
	 *   results: list<array{
	 *     task: array,
	 *     success: bool,
	 *     habitica_id: string|null,
	 *     error: string|null
	 *   }>
	 * }
	 */
	public function syncCalDAVTasksToHabitica(string $userId, ?array $tasks = null): array {
		$this->logger->info('Starting CalDAV to Habitica sync', ['userId' => $userId]);

		// Fetch tasks if not provided
		if ($tasks === null) {
			$tasks = $this->listUserTasks($userId);
		}

		// Fetch existing Habitica tasks and build lookup maps
		$existingHabiticaTasks = $this->getHabiticaTasks($userId, 'todos');
		$lookupMaps = $this->buildTaskLookupMaps($existingHabiticaTasks);

		$results = [
			'created' => 0,
			'failed' => 0,
			'skipped' => 0,
			'results' => [],
		];

		foreach ($tasks as $task) {
			// Skip completed tasks
			if ($task['isCompleted']) {
				$results['skipped']++;
				$results['results'][] = [
					'task' => $task,
					'success' => false,
					'habitica_id' => null,
					'error' => 'Task already completed',
				];
				continue;
			}

			// Skip tasks without a summary
			if (empty($task['summary'])) {
				$results['skipped']++;
				$results['results'][] = [
					'task' => $task,
					'success' => false,
					'habitica_id' => null,
					'error' => 'Task has no summary/title',
				];
				continue;
			}

			// Check if task already exists in Habitica
			$existingTask = $this->findExistingHabiticaTask($task, $lookupMaps);
			if ($existingTask !== null) {
				$results['skipped']++;
				$results['results'][] = [
					'task' => $task,
					'success' => false,
					'habitica_id' => $existingTask['id'] ?? null,
					'error' => 'Task already exists in Habitica',
				];
				$this->logger->debug('Task already exists in Habitica', [
					'userId' => $userId,
					'summary' => $task['summary'],
					'habitica_id' => $existingTask['id'] ?? null,
				]);
				continue;
			}

			// Build and create the task
			$habiticaPayload = $this->buildHabiticaTaskPayload($task);
			$result = $this->createTaskInHabitica($userId, $task, $habiticaPayload);

			// Track results
			if ($result['success']) {
				$results['created']++;
			} else {
				$results['failed']++;
			}
			$results['results'][] = $result;
		}

		$this->logger->info('Completed CalDAV to Habitica sync', [
			'userId' => $userId,
			'created' => $results['created'],
			'failed' => $results['failed'],
			'skipped' => $results['skipped'],
		]);

		return $results;
	}

	/**
	 * Build a VTODO ICS string from a Habitica task.
	 *
	 * @param array $habiticaTask Habitica task data
	 * @return string ICS formatted VTODO
	 */
	private function buildVTodoFromHabiticaTask(array $habiticaTask): string {
		$vcalendar = new VCalendar();
		$vtodo = $vcalendar->add('VTODO', [
			'SUMMARY' => $habiticaTask['text'],
			'UID' => $habiticaTask['id'] ?? uniqid('habitica-'),
			'CREATED' => isset($habiticaTask['createdAt']) ? new \DateTime($habiticaTask['createdAt']) : new \DateTime(),
		]);

		// Add due date if present
		if (!empty($habiticaTask['date'])) {
			try {
				$dueDate = new \DateTime($habiticaTask['date']);
				$vtodo->add('DUE', $dueDate);
			} catch (\Exception $e) {
				$this->logger->warning('Failed to parse Habitica task due date', [
					'task_id' => $habiticaTask['id'] ?? 'unknown',
					'date' => $habiticaTask['date'],
				]);
			}
		}

		// Add completion status
		if (isset($habiticaTask['completed']) && $habiticaTask['completed'] === true) {
			$vtodo->STATUS = 'COMPLETED';
			if (isset($habiticaTask['dateCompleted'])) {
				try {
					$completedDate = new \DateTime($habiticaTask['dateCompleted']);
					$vtodo->add('COMPLETED', $completedDate);
				} catch (\Exception $e) {
					$this->logger->warning('Failed to parse Habitica task completion date', [
						'task_id' => $habiticaTask['id'] ?? 'unknown',
					]);
				}
			}
		} else {
			$vtodo->STATUS = 'NEEDS-ACTION';
		}

		// Add notes if present
		if (!empty($habiticaTask['notes'])) {
			$vtodo->add('DESCRIPTION', $habiticaTask['notes']);
		}

		// Add priority mapping (Habitica: 0.1=Trivial, 1=Easy, 1.5=Medium, 2=Hard)
		// VTODO priority: 1-4 is high, 5 is medium, 6-9 is low
		if (isset($habiticaTask['priority'])) {
			$priority = match (true) {
				$habiticaTask['priority'] >= 2 => 1,    // Hard -> High priority
				$habiticaTask['priority'] >= 1.5 => 5,  // Medium -> Medium priority
				default => 9,                            // Easy/Trivial -> Low priority
			};
			$vtodo->add('PRIORITY', $priority);
		}

		return $vcalendar->serialize();
	}

	/**
	 * Check if a calendar name/URI suggests it supports tasks.
	 *
	 * @param ICreateFromString $calendar Calendar to check
	 * @return bool True if the calendar appears to be for tasks
	 */
	private function isTaskCalendar(ICreateFromString $calendar): bool {
		$name = strtolower($calendar->getDisplayName() ?? '');
		$uri = strtolower($calendar->getUri() ?? '');

		// Common patterns for task calendars
		$taskPatterns = ['task', 'todo', 'aufgabe', 'tarea', 'tarefa'];

		foreach ($taskPatterns as $pattern) {
			if (str_contains($name, $pattern) || str_contains($uri, $pattern)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get the first writable calendar for a user that supports VTODO.
	 * Prefers calendars with "task" or "todo" in their name.
	 *
	 * @param string $userId Nextcloud user ID
	 * @return ICreateFromString|null First writable calendar or null
	 */
	private function getWritableCalendar(string $userId): ?ICreateFromString {
		$principal = 'principals/users/' . $userId;
		$calendars = $this->calendarManager->getCalendarsForPrincipal($principal);

		$writableCalendars = [];
		$taskCalendars = [];

		foreach ($calendars as $calendar) {
			// Check if calendar supports creating from string
			if (!($calendar instanceof ICreateFromString)) {
				continue;
			}

			// Check if calendar is writable
			$permissions = $calendar->getPermissions();
			if (($permissions & Constants::PERMISSION_CREATE) === 0) {
				continue;
			}

			$writableCalendars[] = $calendar;

			// Prefer calendars that appear to be for tasks
			if ($this->isTaskCalendar($calendar)) {
				$taskCalendars[] = $calendar;
			}
		}

		// Prefer task-specific calendars
		if (!empty($taskCalendars)) {
			$calendar = $taskCalendars[0];
			$this->logger->debug('Found task calendar', [
				'userId' => $userId,
				'calendar' => $calendar->getDisplayName(),
				'uri' => $calendar->getUri(),
			]);
			return $calendar;
		}

		// Fall back to any writable calendar
		if (!empty($writableCalendars)) {
			$calendar = $writableCalendars[0];
			$this->logger->debug('Using writable calendar (may not support VTODO)', [
				'userId' => $userId,
				'calendar' => $calendar->getDisplayName(),
				'uri' => $calendar->getUri(),
			]);
			return $calendar;
		}

		$this->logger->warning('No writable calendar found for user', ['userId' => $userId]);
		return null;
	}

	/**
	 * Sync Habitica tasks to CalDAV by creating them as VTODOs.
	 *
	 * Note: This currently only syncs native Habitica tasks (tasks created directly in Habitica).
	 *
	 * Sync behavior:
	 * - Native Habitica tasks (new) → Created in CalDAV
	 * - Native Habitica tasks (existing) → Skipped (already synced)
	 * - CalDAV-originated tasks → Skipped (already exist in CalDAV)
	 *
	 * Tasks are matched by UID to prevent duplicates. CalDAV is the source of truth for
	 * tasks that originated there (marked with nc_caldav_ alias).
	 *
	 * TODO: Implement proper bidirectional sync with CalDAV update support
	 *
	 * @param string $userId The Nextcloud user ID
	 * @param array|null $habiticaTasks Optional array of Habitica tasks. If null, will fetch automatically.
	 * @return array{
	 *   created: int,
	 *   updated: int,
	 *   failed: int,
	 *   skipped: int,
	 *   results: list<array{
	 *     task: array,
	 *     success: bool,
	 *     caldav_uri: string|null,
	 *     error: string|null
	 *   }>
	 * }
	 */
	public function syncHabiticaTasksToCalDAV(string $userId, ?array $habiticaTasks = null): array {
		$this->logger->info('Starting Habitica to CalDAV sync', ['userId' => $userId]);

		// Get writable calendar
		$calendar = $this->getWritableCalendar($userId);
		if ($calendar === null) {
			return [
				'created' => 0,
				'updated' => 0,
				'failed' => 0,
				'skipped' => 0,
				'results' => [[
					'task' => [],
					'success' => false,
					'caldav_uri' => null,
					'error' => 'No writable calendar found for user',
				]],
			];
		}

		// Fetch Habitica tasks if not provided
		if ($habiticaTasks === null) {
			$habiticaTasks = $this->getHabiticaTasks($userId, 'todos');
		}

		// Fetch existing CalDAV tasks to check for duplicates
		$existingCalDAVTasks = $this->listUserTasks($userId);
		$caldavTasksByUri = [];
		$caldavTasksByUid = [];

		foreach ($existingCalDAVTasks as $task) {
			$caldavTasksByUri[$task['uri']] = $task;
			if (!empty($task['uid'])) {
				$caldavTasksByUid[$task['uid']] = $task;
			}
		}

		$results = [
			'created' => 0,
			'updated' => 0,
			'failed' => 0,
			'skipped' => 0,
			'results' => [],
		];

		foreach ($habiticaTasks as $habiticaTask) {
			// Skip tasks without text
			if (empty($habiticaTask['text'])) {
				$results['skipped']++;
				$results['results'][] = [
					'task' => $habiticaTask,
					'success' => false,
					'caldav_uri' => null,
					'error' => 'Task has no text/title',
				];
				continue;
			}

			// If task has our alias prefix, it originated from CalDAV
			// Skip these to avoid sync conflicts - CalDAV is the source of truth
			if (isset($habiticaTask['alias']) && str_starts_with($habiticaTask['alias'], 'nc_caldav_')) {
				$results['skipped']++;
				$results['results'][] = [
					'task' => $habiticaTask,
					'success' => true, // Mark as success since this is intentional
					'caldav_uri' => null,
					'error' => null,
				];

				$this->logger->debug('Skipping task that originated from CalDAV (already exists)', [
					'habitica_alias' => $habiticaTask['alias'],
					'text' => $habiticaTask['text'],
				]);
				continue;
			}

			// This is a native Habitica task
			$habiticaUid = $habiticaTask['id'] ?? uniqid('habitica-');

			// Check if a task with this UID already exists in CalDAV
			if (isset($caldavTasksByUid[$habiticaUid])) {
				$results['skipped']++;
				$results['results'][] = [
					'task' => $habiticaTask,
					'success' => true,
					'caldav_uri' => null,
					'error' => null,
				];

				$this->logger->debug('Skipping task that already exists in CalDAV', [
					'habitica_id' => $habiticaUid,
					'text' => $habiticaTask['text'],
					'existing_caldav_uri' => $caldavTasksByUid[$habiticaUid]['uri'] ?? 'unknown',
				]);
				continue;
			}

			// Create new URI
			$uri = 'habitica-' . $habiticaUid . '.ics';

			try {
				// Build VTODO ICS string
				$icsData = $this->buildVTodoFromHabiticaTask($habiticaTask);

				// Create the task in CalDAV
				$calendar->createFromString($uri, $icsData);

				$this->logger->info('Created task in CalDAV', [
					'userId' => $userId,
					'text' => $habiticaTask['text'],
					'uri' => $uri,
				]);

				$results['results'][] = [
					'task' => $habiticaTask,
					'success' => true,
					'caldav_uri' => $uri,
					'error' => null,
				];

				$results['created']++;
			} catch (CalendarException $e) {
				$error = $e->getMessage();

				// Provide a helpful error message if calendar doesn't support VTODO
				if (str_contains($error, 'VEVENT') || str_contains($error, 'component')) {
					$error = 'The calendar does not support tasks (VTODO). Please create a task list in the Tasks app first.';
					$this->logger->error('Calendar does not support VTODO', [
						'userId' => $userId,
						'calendar' => $calendar->getDisplayName(),
						'text' => $habiticaTask['text'],
						'originalError' => $e->getMessage(),
					]);
				} else {
					$this->logger->error('CalendarException while syncing task to CalDAV', [
						'userId' => $userId,
						'text' => $habiticaTask['text'],
						'error' => $error,
					]);
				}

				$results['failed']++;
				$results['results'][] = [
					'task' => $habiticaTask,
					'success' => false,
					'caldav_uri' => null,
					'error' => $error,
				];
			} catch (\Exception $e) {
				$this->logger->error('Exception while syncing task to CalDAV', [
					'userId' => $userId,
					'text' => $habiticaTask['text'],
					'error' => $e->getMessage(),
				]);

				$results['failed']++;
				$results['results'][] = [
					'task' => $habiticaTask,
					'success' => false,
					'caldav_uri' => null,
					'error' => $e->getMessage(),
				];
			}
		}

		$this->logger->info('Completed Habitica to CalDAV sync', [
			'userId' => $userId,
			'created' => $results['created'],
			'updated' => $results['updated'],
			'failed' => $results['failed'],
			'skipped' => $results['skipped'],
		]);

		return $results;
	}
}
