<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div v-if="loaded" class="research-estimate" role="group" :aria-label="text">
		<span class="research-estimate__text">{{ text }}</span>
		<NcButton variant="tertiary"
			size="small"
			@click="$emit('cancel')">
			{{ t('assistant', 'Cancel') }}
		</NcButton>
		<NcButton ref="startButton"
			variant="secondary"
			size="small"
			@click="$emit('start')">
			{{ startResearchText }}
		</NcButton>
	</div>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'

import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'

/**
 * Tells the user what a research involves before it starts, from the limits and the usual runtime on this server
 */
export default {
	name: 'ResearchEstimate',

	components: {
		NcButton,
	},

	emits: ['start', 'cancel'],

	data: () => ({
		loaded: false,
		// { max_files, duration }, null if it could not be loaded
		estimate: null,
		startResearchText: t('assistant', 'Start research'),
	}),

	computed: {
		text() {
			if (this.estimate === null) {
				return t('assistant', 'A research may take a few minutes')
			}
			const files = n('assistant', 'Reads up to %n file', 'Reads up to %n files', this.estimate.max_files)
			const duration = this.estimate.duration
			const time = duration === null
				? t('assistant', 'may take a few minutes')
				: duration < 60
					? t('assistant', 'usually under a minute')
					: n('assistant', 'usually about %n minute', 'usually about %n minutes', Math.round(duration / 60))
			return files + ' · ' + time
		},
	},

	async mounted() {
		try {
			const response = await axios.get(generateOcsUrl('/apps/assistant/research/estimate'))
			this.estimate = response.data.ocs.data
		} catch (error) {
			console.error('Could not estimate the research', error)
		}
		this.loaded = true
		// Enter starts the research
		await this.$nextTick()
		this.$refs.startButton?.$el?.focus()
	},
}
</script>

<style lang="scss" scoped>
.research-estimate {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: var(--default-grid-baseline);
	padding-inline-start: calc(2 * var(--default-grid-baseline));
	border-inline-start: 2px solid var(--color-border-maxcontrast);
	color: var(--color-text-maxcontrast);
	font-size: var(--font-size-small);

	&__text {
		margin-inline-end: auto;
	}
}
</style>
