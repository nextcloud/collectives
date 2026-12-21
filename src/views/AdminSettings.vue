<!--
  * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  * SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcSettingsSection
		:name="t('collectives', 'Collectives default user folder')"
		:description="t('collectives', 'The default path where collectives are mounted in user home directory')">
		<NcTextField
			id="defaultUserFolder"
			v-model="defaultUserFolder"
			name="defaultUserFolder"
			:label="t('collectives', 'Default user folder')"
			:error="defaultUserFolderError"
			:helperText="defaultUserFolderHint"
			@keydown.enter="saveDefaultUserFolder"
			@blur="saveDefaultUserFolder" />
	</NcSettingsSection>
	<NcSettingsSection
		:name="t('collectives', 'Publish feature')"
		:description="t('collectives', 'Enable or disable the publish feature for collectives. Disabling it prevents new publications, already published websites are not removed.')">
		<div class="publish-settings">
			<NcCheckboxRadioSwitch
				id="isPublishFeatureEnabled"
				v-model="isPublishFeatureEnabled"
				class="publish-switch"
				type="switch"
				@update:modelValue="savePublishFeatureToggle">
				{{ t('collectives', 'Enable publish feature') }}
			</NcCheckboxRadioSwitch>
			<template v-if="isPublishFeatureEnabled">
				<h3 class="publish-settings__heading">
					{{ t('collectives', 'Publish service') }}
				</h3>
				<NcTextField
					id="staticSiteGeneratorUrl"
					v-model="staticSiteGeneratorUrl"
					name="staticSiteGeneratorUrl"
					:label="t('collectives', 'Static site generator URL')"
					:error="staticSiteGeneratorUrlError"
					:helperText="staticSiteGeneratorUrlHint"
					@keydown.enter="saveStaticSiteGeneratorUrl"
					@blur="saveStaticSiteGeneratorUrl" />
				<NcPasswordField
					id="staticSiteGeneratorToken"
					v-model="staticSiteGeneratorToken"
					name="staticSiteGeneratorToken"
					autocomplete="new-password"
					:label="t('collectives', 'Static site generator token')"
					@keydown.enter="saveStaticSiteGeneratorToken"
					@blur="saveStaticSiteGeneratorToken" />
				<NcButton :disabled="isCheckingHealth" @click="checkHealth">
					{{ t('collectives', 'Test connection') }}
				</NcButton>
				<p
					v-if="healthResult"
					class="health-result"
					:class="{ 'health-result--error': !healthResult.success }"
					role="status">
					{{ healthResult.message }}
				</p>
				<NcTextField
					id="staticSiteBaseUrl"
					v-model="staticSiteBaseUrl"
					name="staticSiteBaseUrl"
					:label="t('collectives', 'Website base URL')"
					:error="staticSiteBaseUrlError"
					:helperText="staticSiteBaseUrlHint"
					@keydown.enter="saveStaticSiteBaseUrl"
					@blur="saveStaticSiteBaseUrl" />
				<h3 class="publish-settings__heading">
					{{ t('collectives', 'Limits') }}
				</h3>
				<NcTextField
					id="staticSiteMaxSize"
					v-model="staticSiteMaxSize"
					name="staticSiteMaxSize"
					type="number"
					min="1"
					:max="STATIC_SITE_MAX_SIZE_LIMIT_MEBIBYTES"
					:label="t('collectives', 'Maximum website size in MiB')"
					:error="staticSiteMaxSizeError"
					:helperText="staticSiteMaxSizeHint"
					@keydown.enter="saveStaticSiteMaxSize"
					@blur="saveStaticSiteMaxSize" />
				<NcTextField
					id="staticSiteMaxCount"
					v-model="staticSiteMaxCount"
					name="staticSiteMaxCount"
					type="number"
					min="1"
					:label="t('collectives', 'Maximum number of websites per collective')"
					:error="staticSiteMaxCountError"
					:helperText="staticSiteMaxCountHint"
					@keydown.enter="saveStaticSiteMaxCount"
					@blur="saveStaticSiteMaxCount" />
			</template>
		</div>
	</NcSettingsSection>
</template>

<script setup lang="ts">
import { isAxiosError } from '@nextcloud/axios'
import { showSuccess } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { computed, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcPasswordField from '@nextcloud/vue/components/NcPasswordField'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { checkStaticSiteGeneratorHealth } from '../apis/collectives/staticSites.js'
import { isValidStaticSiteGeneratorUrl } from '../util/staticSiteGeneratorUrl.js'
import { bytesToMebibytes, isPositiveInteger, mebibytesToBytes, STATIC_SITE_MAX_SIZE_LIMIT_MEBIBYTES } from '../util/staticSiteLimits.js'

interface AdminSettingsState {
	default_user_folder: string
	publish_enabled: boolean
	static_site_generator_url: string
	static_site_generator_token: string
	static_site_base_url: string
	static_site_max_size: number
	static_site_max_count: number
}

const adminSettings = loadState<AdminSettingsState>('collectives', 'adminSettings')
let originalDefaultUserFolder = adminSettings.default_user_folder
const defaultUserFolder = ref(adminSettings.default_user_folder)
const isPublishFeatureEnabled = ref(adminSettings.publish_enabled)
let originalStaticSiteGeneratorUrl = adminSettings.static_site_generator_url
const staticSiteGeneratorUrl = ref(adminSettings.static_site_generator_url)
// A saved token is only provided as placeholder
let originalStaticSiteGeneratorToken = adminSettings.static_site_generator_token
const staticSiteGeneratorToken = ref(adminSettings.static_site_generator_token)
let originalStaticSiteBaseUrl = adminSettings.static_site_base_url
const staticSiteBaseUrl = ref(adminSettings.static_site_base_url)
let originalStaticSiteMaxSize = String(bytesToMebibytes(adminSettings.static_site_max_size))
const staticSiteMaxSize = ref(originalStaticSiteMaxSize)
let originalStaticSiteMaxCount = String(adminSettings.static_site_max_count)
const staticSiteMaxCount = ref(originalStaticSiteMaxCount)
const isCheckingHealth = ref(false)
const healthResult = ref<{ success: boolean, message: string } | null>(null)

const defaultUserFolderError = computed(() => {
	return defaultUserFolder.value !== ''
		&& !/^\/[a-zA-Z0-9-_./]+$/.test(defaultUserFolder.value)
})

const defaultUserFolderHint = computed(() => {
	return defaultUserFolderError.value
		? t('collectives', 'Empty string or path starting with "/" is expected')
		: ''
})

const staticSiteGeneratorUrlError = computed(() => {
	return !isValidStaticSiteGeneratorUrl(staticSiteGeneratorUrl.value)
})

const staticSiteGeneratorUrlHint = computed(() => {
	return staticSiteGeneratorUrlError.value
		? t('collectives', 'URL starting with "https://" or "http://" is expected')
		: ''
})

const staticSiteBaseUrlError = computed(() => {
	return staticSiteBaseUrl.value === '' || !isValidStaticSiteGeneratorUrl(staticSiteBaseUrl.value)
})

const staticSiteBaseUrlHint = computed(() => {
	return staticSiteBaseUrlError.value
		? t('collectives', 'URL starting with "https://" or "http://" is expected')
		: t('collectives', 'Shown as address prefix before the website is published')
})

const staticSiteMaxSizeError = computed(() => {
	return !isPositiveInteger(staticSiteMaxSize.value, STATIC_SITE_MAX_SIZE_LIMIT_MEBIBYTES)
})

const staticSiteMaxSizeHint = computed(() => {
	return staticSiteMaxSizeError.value
		? t('collectives', 'Whole number between 1 and {max} is expected', { max: STATIC_SITE_MAX_SIZE_LIMIT_MEBIBYTES })
		: t('collectives', 'Total size of all pages and attachments of a website')
})

const staticSiteMaxCountError = computed(() => {
	return !isPositiveInteger(staticSiteMaxCount.value)
})

const staticSiteMaxCountHint = computed(() => {
	return staticSiteMaxCountError.value
		? t('collectives', 'Whole number of at least 1 is expected')
		: ''
})

/**
 * Saves the default_user_folder setting to the server
 */
async function saveDefaultUserFolder() {
	if (defaultUserFolderError.value || originalDefaultUserFolder === defaultUserFolder.value) {
		return
	}
	globalThis.OCP.AppConfig.setValue('collectives', 'default_user_folder', defaultUserFolder.value, {
		success() {
			originalDefaultUserFolder = defaultUserFolder.value
			showSuccess(t('collectives', 'Saved default user folder'))
		},
	})
}

/**
 * Saves the publish_enabled setting to the server
 */
function savePublishFeatureToggle() {
	globalThis.OCP.AppConfig.setValue('collectives', 'publish_enabled', isPublishFeatureEnabled.value ? 'true' : 'false', {
		success() {
			showSuccess(t('collectives', 'Publish feature setting saved'))
		},
	})
}

/**
 * Saves the static_site_generator_url setting to the server
 */
function saveStaticSiteGeneratorUrl() {
	if (staticSiteGeneratorUrlError.value || originalStaticSiteGeneratorUrl === staticSiteGeneratorUrl.value) {
		return
	}
	globalThis.OCP.AppConfig.setValue('collectives', 'static_site_generator_url', staticSiteGeneratorUrl.value, {
		success() {
			originalStaticSiteGeneratorUrl = staticSiteGeneratorUrl.value
			healthResult.value = null
			showSuccess(t('collectives', 'Saved static site generator URL'))
		},
	})
}

/**
 * Saves the static_site_generator_token setting to the server
 */
function saveStaticSiteGeneratorToken() {
	if (staticSiteGeneratorToken.value === '' || originalStaticSiteGeneratorToken === staticSiteGeneratorToken.value) {
		return
	}
	globalThis.OCP.AppConfig.setValue('collectives', 'static_site_generator_token', staticSiteGeneratorToken.value, {
		success() {
			originalStaticSiteGeneratorToken = staticSiteGeneratorToken.value
			healthResult.value = null
			showSuccess(t('collectives', 'Saved static site generator token'))
		},
	})
}

/**
 * Saves the static_site_base_url setting to the server
 */
function saveStaticSiteBaseUrl() {
	if (staticSiteBaseUrlError.value || originalStaticSiteBaseUrl === staticSiteBaseUrl.value) {
		return
	}
	globalThis.OCP.AppConfig.setValue('collectives', 'static_site_base_url', staticSiteBaseUrl.value, {
		success() {
			originalStaticSiteBaseUrl = staticSiteBaseUrl.value
			showSuccess(t('collectives', 'Saved website base URL'))
		},
	})
}

/**
 * Saves the static_site_max_size setting to the server in bytes
 */
function saveStaticSiteMaxSize() {
	const maxSize = String(staticSiteMaxSize.value).trim()
	if (staticSiteMaxSizeError.value || originalStaticSiteMaxSize === maxSize) {
		return
	}
	globalThis.OCP.AppConfig.setValue('collectives', 'static_site_max_size', String(mebibytesToBytes(Number(maxSize))), {
		success() {
			originalStaticSiteMaxSize = maxSize
			showSuccess(t('collectives', 'Saved maximum website size'))
		},
	})
}

/**
 * Saves the static_site_max_count setting to the server
 */
function saveStaticSiteMaxCount() {
	const maxCount = String(staticSiteMaxCount.value).trim()
	if (staticSiteMaxCountError.value || originalStaticSiteMaxCount === maxCount) {
		return
	}
	globalThis.OCP.AppConfig.setValue('collectives', 'static_site_max_count', maxCount, {
		success() {
			originalStaticSiteMaxCount = maxCount
			showSuccess(t('collectives', 'Saved maximum number of websites per collective'))
		},
	})
}

/**
 * Checks whether the static site generator is reachable with the saved settings
 */
async function checkHealth() {
	isCheckingHealth.value = true
	healthResult.value = null
	try {
		await checkStaticSiteGeneratorHealth()
		healthResult.value = { success: true, message: t('collectives', 'Static site generator is reachable') }
	} catch (error) {
		const message = isAxiosError(error) ? error.response?.data?.ocs?.data?.message : undefined
		healthResult.value = { success: false, message: message ?? t('collectives', 'Could not check the static site generator') }
	} finally {
		isCheckingHealth.value = false
	}
}
</script>

<style lang="scss" scoped>
.publish-settings {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	gap: calc(var(--default-grid-baseline) * 4);
}

.publish-settings > :deep(.input-field) {
	width: 100%;
}

.publish-settings__heading {
	margin-block: calc(var(--default-grid-baseline) * 2) 0;
	font-size: 1.1em;
}

/* Align the switch with the fields below despite its inner padding */
.publish-switch {
	margin-inline-start: calc((var(--default-clickable-area) - var(--icon-height)) / -2);
}

.health-result {
	color: var(--color-success-text);
}

.health-result--error {
	color: var(--color-error-text);
}
</style>
