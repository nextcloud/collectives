<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Unit\Listeners;

use OCA\Circles\Events\CircleDestroyedEvent;
use OCA\Circles\Model\Circle;
use OCA\Collectives\AuditLog\Operation;
use OCA\Collectives\Db\Collective;
use OCA\Collectives\Db\CollectiveMapper;
use OCA\Collectives\Listeners\CircleDestroyedListener;
use OCA\Collectives\Service\CollectiveService;
use OCA\Collectives\Service\NotFoundException;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class CircleDestroyedListenerTest extends TestCase {
	private CollectiveMapper&MockObject $collectiveMapper;
	private CollectiveService&MockObject $collectiveService;
	private IEventDispatcher&MockObject $eventDispatcher;
	private CircleDestroyedListener $listener;
	private CircleDestroyedEvent&MockObject $event;

	protected function setUp(): void {
		parent::setUp();
		$this->collectiveMapper = $this->createMock(CollectiveMapper::class);
		$this->collectiveService = $this->createMock(CollectiveService::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->listener = new CircleDestroyedListener($this->collectiveMapper, $this->collectiveService, $this->eventDispatcher);

		$circle = $this->createMock(Circle::class);
		$circle->method('getSingleId')->willReturn('CircleId');
		$this->event = $this->createMock(CircleDestroyedEvent::class);
		$this->event->method('getCircle')->willReturn($circle);
	}

	public function testPurgeDispatchesAuditEvent(): void {
		$collective = new Collective();
		$collective->setId(123);
		$collective->setCircleId('CircleId');
		$this->collectiveMapper->method('findByCircleId')->with('CircleId', true)->willReturn($collective);
		$this->collectiveService->expects(self::once())->method('purgeCollective')->with($collective);

		$this->eventDispatcher->expects(self::once())
			->method('dispatchTyped')
			->with(self::callback(function (CriticalActionPerformedEvent $event): bool {
				self::assertSame('Collective %s was deleted permanently because its team %s was deleted', $event->getLogMessage());
				self::assertSame(['collectiveId' => 123, 'circleId' => 'CircleId'], $event->getParameters());
				self::assertOperation(Operation::CollectivePurged->value, $event);
				return true;
			}));

		$this->listener->handle($this->event);
	}

	public function testFailedPurgeDispatchesNothing(): void {
		$collective = new Collective();
		$collective->setId(123);
		$collective->setCircleId('CircleId');
		$this->collectiveMapper->method('findByCircleId')->willReturn($collective);
		$this->collectiveService->method('purgeCollective')->willThrowException(new NotFoundException('gone'));

		$this->eventDispatcher->expects(self::never())->method('dispatchTyped');

		$this->listener->handle($this->event);
	}

	public function testWithoutCollectiveDispatchesNothing(): void {
		$this->collectiveMapper->method('findByCircleId')->willReturn(null);

		$this->collectiveService->expects(self::never())->method('purgeCollective');
		$this->eventDispatcher->expects(self::never())->method('dispatchTyped');

		$this->listener->handle($this->event);
	}

	private static function assertOperation(string $operation, CriticalActionPerformedEvent $event): void {
		if (method_exists($event, 'getOperation')) {
			self::assertSame($operation, $event->getOperation());
		}
	}
}
