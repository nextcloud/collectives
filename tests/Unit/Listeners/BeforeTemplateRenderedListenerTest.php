<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Unit\Listeners;

use OCA\Collectives\ConfigLexicon;
use OCA\Collectives\Fs\UserFolderHelper;
use OCA\Collectives\Listeners\BeforeTemplateRenderedListener;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Template\ITemplateManager;
use OCP\IAppConfig;
use OCP\IUserSession;
use Test\TestCase;

class BeforeTemplateRenderedListenerTest extends TestCase {
	private array $initialState = [];
	private BeforeTemplateRenderedListener $listener;

	protected function setUp(): void {
		parent::setUp();

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueBool')
			->willReturnCallback(static fn (string $app, string $key, bool $default = false): bool => $default);
		$appConfig->method('getValueString')
			->willReturnCallback(static fn (string $app, string $key, string $default = ''): string => match ($key) {
				ConfigLexicon::STATIC_SITE_BASE_URL => 'https://sites.example.org/sites/',
				default => $default,
			});
		$appConfig->method('getValueInt')
			->willReturnCallback(static fn (string $app, string $key, int $default = 0): int => match ($key) {
				ConfigLexicon::STATIC_SITE_MAX_COUNT => 5,
				default => $default,
			});
		$initialState = $this->createMock(IInitialState::class);
		$initialState->method('provideInitialState')
			->willReturnCallback(function (string $key, mixed $data): void {
				$this->initialState[$key] = $data;
			});

		$this->listener = new BeforeTemplateRenderedListener(
			$this->createMock(IUserSession::class),
			$this->createMock(UserFolderHelper::class),
			$this->createMock(IEventDispatcher::class),
			$initialState,
			$this->createMock(ITemplateManager::class),
			$appConfig,
		);
	}

	public function testProvidesPublishSettingsAsInitialState(): void {
		$this->listener->handle(new BeforeTemplateRenderedEvent(false, new TemplateResponse('collectives', 'main')));

		self::assertSame('https://sites.example.org/sites/', $this->initialState['static_site_base_url']);
		self::assertSame(5, $this->initialState['static_site_max_count']);
	}
}
