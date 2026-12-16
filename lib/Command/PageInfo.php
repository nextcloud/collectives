<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Collectives\Command;

use OC\Core\Command\Info\FileUtils;
use OCP\Files\File;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class PageInfo extends Command {
	public function __construct(
		private readonly FileUtils $fileUtils,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this
			->setName('collectives:page:info')
			->setDescription('Provide information about a page')
			->addArgument('page', InputArgument::REQUIRED, 'Page id or full Nextcloud path');
	}

	public function execute(InputInterface $input, OutputInterface $output): int {
		$fileInput = $input->getArgument('page');
		$node = $this->fileUtils->getNode($fileInput);

		if (!$node) {
			$output->writeln("<error>page $fileInput not found</error>");
			return self::FAILURE;
		}

		if (!($node instanceof File)) {
			$output->writeln("<error>$fileInput is a directory</error>");
			return self::FAILURE;
		}

		$output->writeln((string)$node->getId());

		return self::SUCCESS;
	}
}
