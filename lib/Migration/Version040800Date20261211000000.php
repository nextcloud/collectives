<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Collectives\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Split the website rendering options of a static site: the `theme` column held the page
 * navigation, which moves to the new `layout` column. The `theme` column now holds the colors.
 */
class Version040800Date20261211000000 extends SimpleMigrationStep {
	// Keep in sync with OCA\Collectives\Db\StaticSite — migrations must not depend on live
	// entity classes, which can change independently of past migrations.
	private const LAYOUTS = ['wiki', 'topnav'];
	private const DEFAULT_LAYOUT = 'wiki';
	private const DEFAULT_THEME = 'greyscale';

	public function __construct(
		private readonly IDBConnection $connection,
	) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('collectives_st_sites')) {
			return null;
		}

		$table = $schema->getTable('collectives_st_sites');
		$changed = false;

		if (!$table->hasColumn('layout')) {
			$table->addColumn('layout', Types::STRING, [
				'notnull' => true,
				'length' => 32,
				'default' => self::DEFAULT_LAYOUT,
			]);
			$changed = true;
		}

		if ($table->hasColumn('theme') && $table->getColumn('theme')->getDefault() !== self::DEFAULT_THEME) {
			$table->getColumn('theme')->setDefault(self::DEFAULT_THEME);
			$changed = true;
		}

		return $changed ? $schema : null;
	}

	/**
	 * Move the layout of existing static sites from the `theme` to the `layout` column and
	 * give them the default theme, as they don't have one yet.
	 */
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('collectives_st_sites')
			|| !$schema->getTable('collectives_st_sites')->hasColumn('theme')) {
			return;
		}

		$qb = $this->connection->getQueryBuilder();
		$qb->update('collectives_st_sites')
			->set('layout', 'theme')
			->where($qb->expr()->in('theme', $qb->createNamedParameter(self::LAYOUTS, IQueryBuilder::PARAM_STR_ARRAY)));
		$qb->executeStatement();

		$qb = $this->connection->getQueryBuilder();
		$qb->update('collectives_st_sites')
			->set('theme', $qb->createNamedParameter(self::DEFAULT_THEME, IQueryBuilder::PARAM_STR))
			->where($qb->expr()->in('theme', $qb->createNamedParameter(self::LAYOUTS, IQueryBuilder::PARAM_STR_ARRAY)));
		$qb->executeStatement();
	}
}
