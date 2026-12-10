<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="friendly-error"
		:class="{ 'friendly-error--warning': isWaiting }"
		:role="isWaiting ? 'status' : 'alert'">
		<p class="friendly-error__title">
			<NcIconSvgWrapper class="friendly-error__status-icon"
				:svg="isWaiting ? scheduleSvg : errorSvg"
				:size="16"
				inline />
			<strong>{{ error.title }}</strong>
		</p>
		<p>{{ error.description }}</p>
		<p v-if="error.adminHint" class="friendly-error__hint">
			{{ error.adminHint }}
			<a :href="aiSettingsUrl">{{ t('assistant', 'Open the AI settings') }}</a>
		</p>
		<p v-else-if="error.contactAdmin" class="friendly-error__hint">
			{{ t('assistant', 'If this keeps happening, contact your administrator.') }}
		</p>
		<div class="friendly-error__actions">
			<NcButton v-if="error.retry && retryable"
				variant="tertiary"
				size="small"
				@click="$emit('retry')">
				<template #icon>
					<NcIconSvgWrapper class="friendly-error__icon" :svg="refreshSvg" />
				</template>
				{{ t('assistant', 'Try again') }}
			</NcButton>
			<NcButton v-if="!isWaiting"
				variant="tertiary"
				size="small"
				:aria-expanded="showDetails ? 'true' : 'false'"
				:aria-controls="detailsId"
				@click="showDetails = !showDetails">
				<template #icon>
					<NcIconSvgWrapper class="friendly-error__icon" :svg="showDetails ? expandLessSvg : expandMoreSvg" />
				</template>
				{{ showDetails ? t('assistant', 'Hide details') : t('assistant', 'Show details') }}
			</NcButton>
		</div>
		<pre v-if="showDetails" :id="detailsId" class="friendly-error__details">{{ error.details }}</pre>
	</div>
</template>

<script>
import expandLessSvg from '@material-symbols/svg-700/outlined/keyboard_arrow_up.svg?raw'
import expandMoreSvg from '@material-symbols/svg-700/outlined/keyboard_arrow_down.svg?raw'
import errorSvg from '@material-symbols/svg-700/outlined/error.svg?raw'
import refreshSvg from '@material-symbols/svg-700/outlined/refresh.svg?raw'
import scheduleSvg from '@material-symbols/svg-700/outlined/schedule.svg?raw'

import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'

import { generateUrl } from '@nextcloud/router'

import { ERROR_CODES } from '../errors.js'

let detailsIdCounter = 0

/**
 * Show an error returned by getFriendlyError(): what happened, what to do, and the technical details on demand
 */
export default {
	name: 'FriendlyError',

	components: {
		NcButton,
		NcIconSvgWrapper,
	},

	props: {
		/**
		 * Result of getFriendlyError()
		 */
		error: {
			type: Object,
			required: true,
		},
		/**
		 * Offer to try again when the error allows it, the parent handles the retry event
		 */
		retryable: {
			type: Boolean,
			default: true,
		},
	},

	emits: ['retry'],

	data() {
		return {
			expandLessSvg,
			expandMoreSvg,
			errorSvg,
			refreshSvg,
			scheduleSvg,
			showDetails: false,
			detailsId: 'assistant-error-details-' + detailsIdCounter++,
			aiSettingsUrl: generateUrl('/settings/admin/ai'),
		}
	},

	computed: {
		// a slow pickup is a warning about a request that may still succeed, it has no technical details
		isWaiting() {
			return this.error.code === ERROR_CODES.SLOW_PICKUP
		},
	},
}
</script>

<style lang="scss" scoped>
.friendly-error {
	margin: calc(2 * var(--default-grid-baseline)) 0;
	padding: var(--default-grid-baseline) 0 var(--default-grid-baseline) calc(3 * var(--default-grid-baseline));
	border-inline-start: 2px solid var(--color-element-error);

	&--warning {
		border-inline-start-color: var(--color-element-warning);
	}

	p {
		margin: 0;
	}

	p + p {
		margin-top: var(--default-grid-baseline);
	}

	&__title {
		display: flex;
		align-items: center;
		gap: var(--default-grid-baseline);
	}

	&__status-icon {
		color: var(--color-error-text);
	}

	&--warning &__status-icon {
		color: var(--color-warning-text);
	}

	&__hint {
		color: var(--color-text-maxcontrast);

		a {
			text-decoration: underline;
		}
	}

	&__actions {
		display: flex;
		flex-wrap: wrap;
		gap: var(--default-grid-baseline);
		// align the button texts with the text above
		margin-top: var(--default-grid-baseline);
		margin-inline-start: calc(-2 * var(--default-grid-baseline));
	}

	&__icon {
		color: var(--color-text-maxcontrast);
	}

	&__details {
		margin-top: calc(2 * var(--default-grid-baseline));
		padding: calc(2 * var(--default-grid-baseline));
		border-radius: var(--border-radius-element);
		background-color: var(--color-background-dark);
		font-size: var(--font-size-small);
		white-space: pre-wrap;
		overflow-wrap: anywhere;
		max-height: 200px;
		overflow-y: auto;
	}
}
</style>
