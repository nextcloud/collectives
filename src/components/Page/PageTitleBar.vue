<!--
  - SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div
		class="page-title-container"
		:class="{
			'full-width-view': isFullWidth,
			'sheet-view': !isFullWidth,
			'without-page-list-toggle': isSinglePageShare,
		}"
		data-cy-collectives="page-title-container">
		<!-- Page emoji or icon -->
		<div
			class="page-title-icon"
			:class="{ mobile: isMobile }">
			<!-- Landing page: collective emoji or CollectivesIcon -->
			<div v-if="isLandingPage && currentCollective.emoji">
				{{ currentCollective.emoji }}
			</div>
			<CollectivesIcon v-else-if="isLandingPage" :size="pageTitleIconSize" fillColor="var(--color-text-maxcontrast)" />

			<!-- Emoji picker if editable -->
			<NcEmojiPicker
				v-else-if="currentCollectiveCanEdit"
				ref="page-emoji-picker"
				showPreview
				allowUnselect
				:selectedEmoji="currentPage.emoji"
				@select="onSelectEmoji"
				@unselect="onUnselectEmoji">
				<NcButton
					variant="tertiary"
					:aria-label="t('collectives', 'Select emoji for page')"
					:title="t('collectives', 'Select emoji')"
					class="button-emoji-page"
					:class="{ mobile: isMobile }"
					:disabled="!networkOnline"
					@click.prevent>
					<template #icon>
						<NcLoadingIcon
							v-if="emojiButtonIsLoading"
							:size="pageTitleIconSize"
							fillColor="var(--color-text-maxcontrast)" />
						<div v-else-if="currentPage.emoji">
							{{ currentPage.emoji }}
						</div>
						<EmoticonIcon
							v-else
							class="emoji-picker-emoticon"
							:size="pageTitleIconSize"
							fillColor="var(--color-text-maxcontrast)" />
					</template>
				</NcButton>
			</NcEmojiPicker>

			<!-- Page emoji or PageIcon if not editable -->
			<template v-else>
				<div v-if="currentPage.emoji">
					{{ currentPage.emoji }}
				</div>
				<EmoticonIcon
					v-else
					class="emoji-picker-emoticon"
					:size="pageTitleIconSize"
					fillColor="var(--color-text-maxcontrast)" />
			</template>
		</div>

		<!-- Page title -->
		<PageTitle
			v-if="isLandingPage"
			ref="pageTitle"
			:modelValue="currentCollective.name"
			disabled />
		<PageTitle
			v-else
			ref="pageTitle"
			v-model="newTitle"
			:placeholder="t('collectives', 'Title')"
			:disabled="!currentCollectiveCanEdit || !networkOnline"
			@blur="onTitleBlur()"
			@save="$emit('saveEditor')"
			@submit="onSubmit()" />

		<div class="titlebar-buttons">
			<!-- Edit button if editable -->
			<EditButton
				v-if="currentCollectiveCanEdit"
				:mobile="isMobile"
				class="edit-button" />

			<!-- Actions menu -->
			<PageActionMenu
				:pageId="currentPage.id"
				:parentId="currentPage.parentId"
				:timestamp="currentPage.timestamp"
				:lastUserId="currentPage.lastUserId"
				:lastUserDisplayName="currentPage.lastUserDisplayName"
				:isLandingPage
				:networkOnline />

			<NcButton
				v-if="!isMobile && !showingSidebar"
				:aria-label="t('collectives', 'Open sidebar')"
				class="page-sidebar-button"
				variant="tertiary"
				@click="toggleSidebar()">
				<template #icon>
					<DockRightIcon :size="20" />
				</template>
			</NcButton>
		</div>
	</div>
</template>

<script>
import { showError } from '@nextcloud/dialogs'
import { subscribe, unsubscribe } from '@nextcloud/event-bus'
import { t } from '@nextcloud/l10n'
import { useIsMobile } from '@nextcloud/vue/composables/useIsMobile'
import { mapActions, mapState } from 'pinia'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmojiPicker from '@nextcloud/vue/components/NcEmojiPicker'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import DockRightIcon from 'vue-material-design-icons/DockRight.vue'
import EmoticonIcon from 'vue-material-design-icons/EmoticonOutline.vue'
import CollectivesIcon from '../Icon/CollectivesIcon.vue'
import EditButton from './EditButton.vue'
import PageActionMenu from './PageActionMenu.vue'
import PageTitle from './PageTitle.vue'
import { useNetworkState } from '../../composables/useNetworkState.js'
import pageMixin from '../../mixins/pageMixin.js'
import { useCollectivesStore } from '../../stores/collectives.js'
import { usePagesStore } from '../../stores/pages.js'
import { useRootStore } from '../../stores/root.js'

export default {
	name: 'PageTitleBar',

	components: {
		CollectivesIcon,
		DockRightIcon,
		EditButton,
		EmoticonIcon,
		NcButton,
		NcEmojiPicker,
		NcLoadingIcon,
		PageActionMenu,
		PageTitle,
	},

	mixins: [
		pageMixin,
	],

	props: {
		isFullWidth: {
			type: Boolean,
			required: true,
		},
	},

	emits: [
		'focusEditor',
		'saveEditor',
	],

	setup() {
		const isMobile = useIsMobile()
		const { networkOnline } = useNetworkState()
		return { isMobile, networkOnline }
	},

	data() {
		return {
			newTitle: '',
		}
	},

	computed: {
		...mapState(useRootStore, ['loading', 'showingSidebar']),

		...mapState(useCollectivesStore, [
			'currentCollective',
			'currentCollectiveCanEdit',
		]),

		...mapState(usePagesStore, [
			'currentPage',
			'currentPageId',
			'currentPagePath',
			'isIndexPage',
			'isLandingPage',
			'isSinglePageShare',
			'isTextEdit',
		]),

		titleChanged() {
			return this.newTitle && this.newTitle !== this.currentPage.title
		},

		documentTitle() {
			const { filePath, title } = this.currentPage
			const parts = [
				this.currentCollective.name,
				t('collectives', 'Collectives'),
				'Nextcloud',
			]
			if (!this.isLandingPage) {
				// Add parent page names in reverse order
				filePath.split('/').forEach((part) => part && parts.unshift(part))
				if (!this.isIndexPage) {
					parts.unshift(title)
				}
			}
			return parts.join(' - ')
		},

		emojiButtonIsLoading() {
			return this.loading(`pageEmoji-${this.currentPageId}`)
		},

		pageTitleIconSize() {
			return this.isMobile ? 25 : 30
		},
	},

	watch: {
		documentTitle: function() {
			document.title = this.documentTitle
		},

		currentPageId: function() {
			this.initTitleEntry()
		},

		'currentPage.title': function(newTitle, oldTitle) {
			if (this.newTitle === oldTitle) {
				this.newTitle = newTitle
			}
		},
	},

	mounted() {
		document.title = this.documentTitle
		this.initTitleEntry()

		subscribe('collectives:page:open-emoji-picker', this.openPageEmojiPicker)
	},

	beforeUnmount() {
		unsubscribe('collectives:page:open-emoji-picker', this.openPageEmojiPicker)
	},

	methods: {
		t,

		...mapActions(useRootStore, ['done', 'toggleSidebar']),

		...mapActions(usePagesStore, [
			'getPages',
			'renamePage',
		]),

		initTitleEntry() {
			if (this.loading('newPageTitle')) {
				this.newTitle = ''
				this.$nextTick(() => {
					// Delay focus to prevent focus being stolen via race condition
					setTimeout(() => {
						this.$refs.pageTitle.focus()
					}, 50)
				})
				this.done('newPageTitle')
				return
			}
			this.newTitle = this.currentPage.title
		},

		async onSelectEmoji(emoji) {
			await this.setEmoji(this.currentPageId, emoji)
		},

		onUnselectEmoji() {
			return this.onSelectEmoji('')
		},

		openPageEmojiPicker() {
			this.$refs['page-emoji-picker'].open = true
		},

		/**
		 * Rename currentPage on the server
		 */
		async onTitleBlur() {
			if (!this.titleChanged) {
				return
			}
			try {
				await this.renamePage(this.newTitle)
				// The resulting title may be different due to sanitizing
				this.newTitle = this.currentPage.title
				this.getPages(false)
				await this.$router.replace(this.currentPagePath)
			} catch (e) {
				console.error(e)
				showError(t('collectives', 'Could not rename the page'))
			}
		},

		async onSubmit() {
			if (this.isTextEdit) {
				this.$emit('focusEditor')
			} else {
				await this.onTitleBlur()
			}
		},
	},
}
</script>

<style scoped lang="scss">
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

	&.without-page-list-toggle {
		--page-list-toggle-space: 0px;
	}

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

.titlebar-buttons {
	display: flex;
	gap: 4px;
	align-items: center;
}
</style>

<style lang="scss">
@media print {
	/* Don't print emoticon button (if page doesn't have an emoji set) */
	.edit-button, .action-item, .emoji-picker-emoticon {
		display: none !important;
	}
}
</style>
