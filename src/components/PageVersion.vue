<!--
  - SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="page-container">
		<div
			class="page-title-container"
			:class="{
				'full-width-view': isFullWidth,
				'sheet-view': !isFullWidth,
			}"
			data-cy-collective="page-title-container">
			<div class="page-title-icon">
				<div v-if="currentPage.emoji">
					{{ currentPage.emoji }}
				</div>
				<EmoticonIcon
					v-else
					class="emoji-picker-emoticon"
					:size="pageTitleIconSize"
					fillColor="var(--color-text-maxcontrast)" />
			</div>

			<PageTitle
				class="title title-version"
				:modelValue="versionTitle"
				disabled />
			<NcButton
				:title="t('collectives', 'Restore this version')"
				:aria-label="t('collectives', 'Restore this version')"
				:disabled="loadFailed"
				class="titleform-button"
				@click="onRestoreVersion">
				<template #icon>
					<RestoreIcon :size="20" />
				</template>
				{{ t('collectives', 'Restore') }}
			</NcButton>
			<NcActions>
				<NcActionButton closeAfterClick @click="closeVersions">
					<template #icon>
						<DockRightIcon :size="20" />
					</template>
				</NcActionButton>
			</NcActions>
		</div>
		<div
			id="text-container"
			:class="[isFullWidth ? 'full-width-view' : 'sheet-view']">
			<SkeletonLoading v-show="!contentLoaded" class="page-content-skeleton" type="text" />
			<NcEmptyContent
				v-if="loadFailed"
				:name="t('collectives', 'Could not load this version')">
				<template #icon>
					<AlertCircleOutlineIcon />
				</template>
			</NcEmptyContent>
			<div
				v-show="contentLoaded && !loadFailed"
				ref="readerEl"
				data-collectives-el="reader"
				data-cy-collectives="reader" />
		</div>
	</div>
</template>

<script>
import { t } from '@nextcloud/l10n'
import { useIsMobile } from '@nextcloud/vue/composables/useIsMobile'
import { mapActions, mapState } from 'pinia'
import { ref } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import AlertCircleOutlineIcon from 'vue-material-design-icons/AlertCircleOutline.vue'
import DockRightIcon from 'vue-material-design-icons/DockRight.vue'
import EmoticonIcon from 'vue-material-design-icons/EmoticonOutline.vue'
import RestoreIcon from 'vue-material-design-icons/Restore.vue'
import PageTitle from './Page/PageTitle.vue'
import SkeletonLoading from './SkeletonLoading.vue'
import { useReader } from '../composables/useReader.ts'
import pageContentMixin from '../mixins/pageContentMixin.js'
import { usePagesStore } from '../stores/pages.js'
import { useRootStore } from '../stores/root.js'
import { useVersionsStore } from '../stores/versions.js'

export default {
	name: 'PageVersion',

	components: {
		AlertCircleOutlineIcon,
		DockRightIcon,
		EmoticonIcon,
		NcActionButton,
		NcActions,
		NcButton,
		NcEmptyContent,
		PageTitle,
		RestoreIcon,
		SkeletonLoading,
	},

	mixins: [
		pageContentMixin,
	],

	setup() {
		const isMobile = useIsMobile()
		const content = ref('')
		const { reader, readerEl, setupReader } = useReader(content)
		return { content, isMobile, reader, readerEl, setupReader }
	},

	data() {
		return {
			loadFailed: false,
		}
	},

	computed: {
		...mapState(useRootStore, ['loading']),
		...mapState(useVersionsStore, ['selectedVersion']),
		...mapState(usePagesStore, [
			'currentPage',
			'currentPageId',
			'title',
		]),

		isFullWidth() {
			return this.currentPage.isFullWidth
		},

		pageTitleIconSize() {
			return this.isMobile ? 25 : 30
		},

		versionTitle() {
			return `${this.title} (${this.selectedVersion.basename})`
		},

		contentLoaded() {
			return !!this.content || !this.loading(`version-${this.currentPageId}-${this.selectedVersion.mtime}`)
		},
	},

	watch: {
		'selectedVersion.mtime': function() {
			this.content = ''
			this.loadFailed = false
			this.getPageContent()
		},
	},

	mounted() {
		this.pageInfoBarPage = {}
		this.setupReader(this.currentPage)
		this.getPageContent()
	},

	methods: {
		t,

		...mapActions(useRootStore, ['done', 'hideSidebar', 'load']),
		...mapActions(useVersionsStore, [
			'restoreVersion',
			'selectVersion',
		]),

		closeVersions() {
			this.selectVersion(null)
			this.hideSidebar()
		},

		/**
		 * Revert page to an old version
		 */
		async onRestoreVersion() {
			this.restoreVersion(this.selectedVersion)
		},

		async getPageContent() {
			this.load(`version-${this.currentPageId}-${this.selectedVersion.mtime}`)
			const content = await this.fetchPageContent(this.selectedVersion.url)
			this.loadFailed = content === null
			this.content = content ?? ''
			this.done(`version-${this.currentPageId}-${this.selectedVersion.mtime}`)
		},
	},
}
</script>

<style lang="scss" scoped>
.page-title-container {
	/* Leave space for the page list toggle */
	--page-list-toggle-space: calc(var(--default-clickable-area) + var(--default-grid-baseline));
	display: flex;
	max-width: 100%;
	min-height: 48px;
	margin-inline-start: var(--page-list-toggle-space);
	padding: 0 8px;
	align-items: center;
	background-color: var(--color-main-background);

	&.sheet-view {
		margin-inline-start: max(var(--page-list-toggle-space), calc(50% - (var(--text-editor-max-width, var(--text-editor-max-width-default)) / 2)));
	}

	.button-emoji-page {
		font-size: 0.8em;
	}
}

.page-title-icon {
	font-size: 1.8em;
}

.title-version :deep(input[type="text"]) {
	color: var(--color-text-maxcontrast);
}

.page-content-skeleton {
	padding-top: var(--default-clickable-area);
}
</style>
