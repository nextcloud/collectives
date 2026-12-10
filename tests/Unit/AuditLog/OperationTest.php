<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Unit\AuditLog;

use OCA\Collectives\AuditLog\Operation;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use Test\TestCase;

class OperationTest extends TestCase {
	public static function operationProvider(): array {
		return array_map(static fn (Operation $operation): array => [$operation], Operation::cases());
	}

	/**
	 * @dataProvider operationProvider
	 */
	public function testOperationMatchesFormat(Operation $operation): void {
		self::assertMatchesRegularExpression('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/', $operation->value);
		self::assertStringStartsWith('collectives.', $operation->value);
	}

	public function testEventCarriesMessageParametersAndOperation(): void {
		$event = Operation::CollectiveTrashed->event('Collective %s of team %s was moved to trash', ['collectiveId' => 1, 'circleId' => 'abc']);

		self::assertSame('Collective %s of team %s was moved to trash', $event->getLogMessage());
		self::assertSame(['collectiveId' => 1, 'circleId' => 'abc'], $event->getParameters());
		self::assertFalse($event->getObfuscateParameters());
		self::assertOperation('collectives.collective.trashed', $event);
	}

	public function testEventReplacesNullParametersWithEmptyStrings(): void {
		$event = Operation::CollectiveCreated->event('Collective %s was created for team %s', ['collectiveId' => 1, 'circleId' => null]);

		self::assertSame(['collectiveId' => 1, 'circleId' => ''], $event->getParameters());
	}

	private static function assertOperation(string $operation, CriticalActionPerformedEvent $event): void {
		if (method_exists($event, 'getOperation')) {
			self::assertSame($operation, $event->getOperation());
		}
	}
}
