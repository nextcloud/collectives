<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Collectives\Listeners;

use OCA\Collectives\AppInfo\Application;
use OCA\Collectives\ConfigLexicon;
use OCA\Collectives\Fs\UserFolderHelper;
use OCA\Collectives\Service\NotFoundException;
use OCA\Collectives\Service\NotPermittedException;
use OCA\Guests\GuestManager;
use OCA\Text\Event\LoadEditor;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Template\ITemplateManager;
use OCP\IAppConfig;
use OCP\IUserSession;
use OCP\Server;
use OCP\Util;

/** @template-implements IEventListener<Event|BeforeTemplateRenderedEvent> */
class BeforeTemplateRenderedListener implements IEventListener {
	public function __construct(
		private readonly IUserSession $userSession,
		private readonly UserFolderHelper $userFolderHelper,
		private readonly IEventDispatcher $eventDispatcher,
		private readonly IInitialState $initialState,
		private readonly ITemplateManager $templateManager,
		private readonly IAppConfig $appConfig,
	) {
	}

	/**
	 * @throws NotPermittedException
	 */
	public function handle(Event $event): void {
		if (!($event instanceof BeforeTemplateRenderedEvent)) {
			return;
		}

		$userFolder = '';
		$isGuest = false;
		if ($event->isLoggedIn()) {
			Util::addStyle(Application::APP_NAME, Application::APP_NAME . '-icons');

			// Get Collectives user folder for users
			$userId = $this->userSession->getUser()?->getUID();
			if ($userId === null) {
				throw new NotFoundException('Session user not found');
			}
			$userFolder = $this->userFolderHelper->getUserFolderSetting($userId);

			if (class_exists(GuestManager::class)) {
				$isGuest = Server::get(GuestManager::class)->isGuest($userId);
			}
		}

		Util::addInitScript('collectives', 'collectives-init');
		Util::addStyle('collectives', 'collectives-init');

		$isCollectivesResponse = $event->getResponse()->getApp() === Application::APP_NAME;
		if ($isCollectivesResponse && class_exists(LoadEditor::class)) {
			$this->eventDispatcher->dispatchTyped(new LoadEditor());
		}

		// Provide Collectives user folder as initial state
		$this->initialState->provideInitialState('user_folder', $userFolder);
		$this->initialState->provideInitialState('templates', $this->templateManager->listCreators());
		$this->initialState->provideInitialState('is_guest', $isGuest);

		// Provide admin settings as initial state
		$this->initialState->provideInitialState('publish_enabled', $this->appConfig->getValueBool('collectives', ConfigLexicon::PUBLISH_ENABLED, ConfigLexicon::PUBLISH_ENABLED_DEFAULT));
		$this->initialState->provideInitialState('static_site_base_url', $this->appConfig->getValueString('collectives', ConfigLexicon::STATIC_SITE_BASE_URL, ConfigLexicon::STATIC_SITE_BASE_URL_DEFAULT));
		$this->initialState->provideInitialState('static_site_max_count', $this->appConfig->getValueInt('collectives', ConfigLexicon::STATIC_SITE_MAX_COUNT, ConfigLexicon::STATIC_SITE_MAX_COUNT_DEFAULT));
	}
}
