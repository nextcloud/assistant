<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="agency-diff" role="group" :aria-label="t('assistant', 'Changes to the content')">
		<span v-if="loading" class="diff-status">
			<NcLoadingIcon :size="16" /> {{ t('assistant', 'Computing changes…') }}
		</span>
		<template v-else>
			<span v-if="unchanged" class="diff-status">
				{{ t('assistant', 'No changes') }}
			</span>
			<template v-else>
				<span class="diff-summary">
					{{ n('assistant', '+%n line', '+%n lines', added) }} ·
					{{ n('assistant', '−%n line', '−%n lines', removed) }}
				</span>
				<div class="diff-rows">
					<div v-for="(row, index) in rows"
						:key="index"
						class="diff-row"
						:class="'diff-row-' + row.type">
						<span class="diff-marker">{{ markers[row.type] }}</span>
						<span v-if="row.type === 'collapsed'" class="diff-collapsed">
							{{ n('assistant', '%n unchanged line', '%n unchanged lines', row.count) }}
						</span>
						<span v-else class="diff-text">{{ row.text }}</span>
					</div>
				</div>
			</template>
		</template>
	</div>
</template>

<script>
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'

export default {
	name: 'AgencyContentDiff',

	components: {
		NcLoadingIcon,
	},

	props: {
		rows: {
			type: Array,
			default: () => [],
		},
		added: {
			type: Number,
			default: 0,
		},
		removed: {
			type: Number,
			default: 0,
		},
		loading: {
			type: Boolean,
			default: false,
		},
	},

	data: () => {
		return {
			markers: {
				added: '+',
				removed: '−',
				context: ' ',
				collapsed: '⋮',
			},
		}
	},

	computed: {
		// no rows and nothing counted: the replacement changes nothing
		unchanged() {
			return this.rows.length === 0 && this.added === 0 && this.removed === 0
		},
	},
}
</script>

<style lang="scss" scoped>
.agency-diff {
	width: 100%;
	display: flex;
	flex-direction: column;
	gap: 4px;

	.diff-status {
		color: var(--color-text-maxcontrast);
	}

	.diff-summary {
		font-weight: bold;
	}

	.diff-rows {
		overflow: auto;
		max-height: 240px;
		font-family: var(--font-family-monospace, monospace);
		font-size: var(--font-size-small, 13px);
		border-radius: var(--border-radius);
		border: 1px solid var(--color-border);
	}

	.diff-row {
		display: flex;
		white-space: pre-wrap;
		overflow-wrap: anywhere;

		.diff-marker {
			flex-shrink: 0;
			width: 16px;
			text-align: center;
			user-select: none;
		}

		&.diff-row-added {
			background-color: color-mix(in srgb, var(--color-element-success) 20%, transparent);
		}

		&.diff-row-removed {
			background-color: color-mix(in srgb, var(--color-element-error) 20%, transparent);
		}

		&.diff-row-collapsed {
			color: var(--color-text-maxcontrast);
		}
	}
}
</style>
