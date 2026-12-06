<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Chen Asraf <contact@casraf.dev>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Habitica\Command;

use OCA\Habitica\Sync\SyncRunner;
use OCP\IUserManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

/**
 * `occ habitica:reset-links <user>` — forget how a user's tasks pair with Habitica, without
 * deleting anything on either side. Their task lists wait for a new First Sync review.
 *
 * @psalm-api
 */
class ResetLinks extends Command {
	public function __construct(
		private SyncRunner $runner,
		private IUserManager $users,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this
			->setName('habitica:reset-links')
			->setDescription('Forget how a user\'s tasks pair with Habitica, so they pair again after a review')
			->addArgument('user', InputArgument::REQUIRED, 'The user whose links to reset')
			->addOption('yes', 'y', InputOption::VALUE_NONE, 'Do not ask for confirmation');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$uid = (string)$input->getArgument('user');
		if (!$this->users->userExists($uid)) {
			$output->writeln('<error>No user ' . $uid . '.</error>');
			return 1;
		}

		if (!$input->getOption('yes')) {
			$helper = $this->getHelper('question');
			$question = new ConfirmationQuestion('Forget every link between ' . $uid . '\'s tasks and Habitica? Nothing is deleted, and nothing syncs until they review it. [y/N] ', false);
			if (!$helper instanceof QuestionHelper || !$helper->ask($input, $output, $question)) {
				$output->writeln('Nothing changed.');
				return 0;
			}
		}

		$removed = $this->runner->resetLinks($uid);
		if ($removed === null) {
			$output->writeln('<error>A sync is running for ' . $uid . '; try again in a moment.</error>');
			return 1;
		}
		$output->writeln('<info>Removed ' . $removed . ' link(s).</info> ' . $uid . ' can review how their tasks pair again on the Sync page of Habitica Sync.');
		return 0;
	}
}
