<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Util;

/**
 * Typed reads out of decoded, untyped JSON.
 */
final class Json {
	/**
	 * @return array<array-key, mixed>
	 */
	public static function asArray(mixed $value): array {
		return is_array($value) ? $value : [];
	}

	/**
	 * @param array<array-key, mixed> $data
	 */
	public static function intAt(array $data, string $key): ?int {
		if (!array_key_exists($key, $data)) {
			return null;
		}
		/** @psalm-suppress MixedAssignment checked right below */
		$value = $data[$key];
		return is_int($value) ? $value : null;
	}

	/**
	 * @param array<array-key, mixed> $data
	 */
	public static function numberAt(array $data, string $key): ?float {
		if (!array_key_exists($key, $data)) {
			return null;
		}
		/** @psalm-suppress MixedAssignment checked right below */
		$value = $data[$key];
		return is_int($value) || is_float($value) ? (float)$value : null;
	}

	/**
	 * Reads a non-empty string nested under the given keys, or null when any step is missing.
	 *
	 * @param array<array-key, mixed> $data
	 */
	public static function stringAt(array $data, string ...$path): ?string {
		$node = $data;
		foreach ($path as $key) {
			if (!is_array($node) || !array_key_exists($key, $node)) {
				return null;
			}
			/** @psalm-suppress MixedAssignment walking untyped JSON one level at a time */
			$node = $node[$key];
		}
		return is_string($node) && $node !== '' ? $node : null;
	}
}
