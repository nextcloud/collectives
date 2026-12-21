<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Collectives\Settings;

use OCA\Collectives\AppInfo\Application;
use OCA\Collectives\ConfigLexicon;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IAppConfig;
use OCP\Settings\ISettings;
use OCP\Util;

class Admin implements ISettings {
	public const TOKEN_PLACEHOLDER = '********';

	public function __construct(
		private readonly IAppConfig $appConfig,
		private readonly IInitialState $initialState,
	) {
	}

	public function getForm(): TemplateResponse {
		$parameters = [
			'default_user_folder' => $this->appConfig->getValueString('collectives', ConfigLexicon::DEFAULT_USER_FOLDER, ''),
			'publish_enabled' => $this->appConfig->getValueBool('collectives', ConfigLexicon::PUBLISH_ENABLED, ConfigLexicon::PUBLISH_ENABLED_DEFAULT),
			'static_site_generator_url' => $this->appConfig->getValueString('collectives', ConfigLexicon::STATIC_SITE_GENERATOR_URL),
			// The token itself must not be rendered into the page, so a set token is replaced by a placeholder
			'static_site_generator_token' => $this->appConfig->getValueString('collectives', ConfigLexicon::STATIC_SITE_GENERATOR_TOKEN) === '' ? '' : self::TOKEN_PLACEHOLDER,
			'static_site_base_url' => $this->appConfig->getValueString('collectives', ConfigLexicon::STATIC_SITE_BASE_URL, ConfigLexicon::STATIC_SITE_BASE_URL_DEFAULT),
			'static_site_max_size' => $this->appConfig->getValueInt('collectives', ConfigLexicon::STATIC_SITE_MAX_SIZE, ConfigLexicon::STATIC_SITE_MAX_SIZE_DEFAULT),
			'static_site_max_count' => $this->appConfig->getValueInt('collectives', ConfigLexicon::STATIC_SITE_MAX_COUNT, ConfigLexicon::STATIC_SITE_MAX_COUNT_DEFAULT),
		];
		$this->initialState->provideInitialState('adminSettings', $parameters);

		Util::addStyle(Application::APP_NAME, Application::APP_NAME . '-settings-admin');
		Util::addScript(Application::APP_NAME, Application::APP_NAME . '-settings-admin');
		return new TemplateResponse(Application::APP_NAME, 'settings-admin', renderAs: '');
	}

	public function getSection(): string {
		return 'additional';
	}

	public function getPriority(): int {
		return 90;
	}
}
