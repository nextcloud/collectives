<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Unit\Listeners;

use OCA\Circles\Events\EditingCircleEvent;
use OCA\Circles\Model\Circle;
use OCA\Circles\Model\Federated\FederatedEvent;
use OCA\Circles\Tools\Model\SimpleDataStore;
use OCA\Collectives\Db\Collective;
use OCA\Collectives\Db\CollectiveMapper;
use OCA\Collectives\Listeners\CircleEditingEventListener;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Events\InvalidateMountCacheEvent;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Test\TestCase;

class CircleEditingEventListenerTest extends TestCase {
	private CollectiveMapper&MockObject $collectiveMapper;
	private IEventDispatcher&MockObject $eventDispatcher;
	private CircleEditingEventListener $listener;

	protected function setUp(): void {
		parent::setUp();
		$this->collectiveMapper = $this->createMock(CollectiveMapper::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->listener = new CircleEditingEventListener($this->collectiveMapper, new AsciiSlugger(), $this->eventDispatcher);
	}

	private function getEvent(array $params): EditingCircleEvent&MockObject {
		$circle = $this->createMock(Circle::class);
		$circle->method('getSingleId')->willReturn('CircleId');
		$federatedEvent = $this->createMock(FederatedEvent::class);
		$federatedEvent->method('getParams')->willReturn(new SimpleDataStore($params));
		$event = $this->createMock(EditingCircleEvent::class);
		$event->method('getCircle')->willReturn($circle);
		$event->method('getFederatedEvent')->willReturn($federatedEvent);
		return $event;
	}

	public function testRenameUpdatesSlugAndInvalidatesMountCache(): void {
		$collective = new Collective();
		$collective->setId(123);
		$this->collectiveMapper->method('findByCircleId')->with('CircleId')->willReturn($collective);
		$this->collectiveMapper->expects(self::once())->method('update')->with($collective);
		$this->eventDispatcher->expects(self::once())
			->method('dispatchTyped')
			->with(self::isInstanceOf(InvalidateMountCacheEvent::class));

		$this->listener->handle($this->getEvent(['name' => 'New name']));

		self::assertSame('New-name', $collective->getSlug());
	}

	public function testNoRenameDoesNotInvalidateMountCache(): void {
		$this->collectiveMapper->method('findByCircleId')->willReturn(new Collective());
		$this->collectiveMapper->expects(self::never())->method('update');
		$this->eventDispatcher->expects(self::never())->method('dispatchTyped');

		$this->listener->handle($this->getEvent(['description' => 'Changed']));
	}

	public function testNoCollectiveDoesNotInvalidateMountCache(): void {
		$this->collectiveMapper->method('findByCircleId')->willReturn(null);
		$this->eventDispatcher->expects(self::never())->method('dispatchTyped');

		$this->listener->handle($this->getEvent(['name' => 'New name']));
	}
}
