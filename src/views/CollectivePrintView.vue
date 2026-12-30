<!--
  - SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<CollectivePrint v-if="currentCollective" />
	<NcAppContent v-else>
		<NcEmptyContent v-if="loading('collectives')" />
		<CollectiveNotFound v-else />
	</NcAppContent>
</template>

<script>
import { mapActions, mapState } from 'pinia'
import { defineAsyncComponent } from 'vue'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import CollectiveNotFound from '../components/CollectiveNotFound.vue'
import { useCollectivesStore } from '../stores/collectives.js'
import { useRootStore } from '../stores/root.js'

export default {
	name: 'CollectivePrintView',

	components: {
		NcAppContent,
		CollectivePrint: defineAsyncComponent(
			() => import('../components/CollectivePrint.vue'),
		),
		CollectiveNotFound,
		NcEmptyContent,
	},

	computed: {
		...mapState(useRootStore, ['loading']),
		...mapState(useCollectivesStore, ['currentCollective']),
	},

	created() {
		this.setPrintView()
	},

	methods: {
		...mapActions(useRootStore, ['setPrintView']),
	},
}
</script>

<style>
@media print {
	/* Shrink to body to prevent empty pages */
	body {
		height: fit-content;
	}

	#content-vue {
		position: static;
		overflow: visible;
		height: auto;
	}
}
</style>
