<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section v-if="example && isEmpty" class="tool-example">
		<p class="tool-example__title">
			{{ t('assistant', 'Example') }}
		</p>
		<dl class="tool-example__pairs">
			<template v-for="(value, key) in example.inputs" :key="key">
				<dt>{{ taskType.inputShape[key].name }}</dt>
				<dd>{{ value }}</dd>
			</template>
			<dt>{{ outputName }}</dt>
			<dd>{{ example.output }}</dd>
		</dl>
		<NcButton variant="tertiary"
			size="small"
			@click="$emit('try', example.inputs)">
			<template #icon>
				<NcIconSvgWrapper :svg="editNoteSvg" :size="16" />
			</template>
			{{ t('assistant', 'Try with this example') }}
		</NcButton>
	</section>
</template>

<script>
import EditNoteSvg from '@material-symbols/svg-700/outlined/edit_note.svg?raw'

import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'

import { getToolExample } from '../toolExamples.js'

export default {
	name: 'ToolExample',

	components: {
		NcButton,
		NcIconSvgWrapper,
	},

	props: {
		taskType: {
			type: Object,
			required: true,
		},
		inputs: {
			type: Object,
			default: () => ({}),
		},
	},

	emits: ['try'],

	data() {
		return {
			editNoteSvg: EditNoteSvg,
		}
	},

	computed: {
		example() {
			const example = getToolExample(this.taskType.id)
			// a provider may change the input shape, only show examples that fit it
			if (example === null || !Object.keys(example.inputs).every(key => this.taskType.inputShape?.[key])) {
				return null
			}
			return example
		},
		isEmpty() {
			return Object.keys(this.example.inputs).every(key => !this.inputs?.[key])
		},
		outputName() {
			return Object.values(this.taskType.outputShape ?? {})[0]?.name ?? ''
		},
	},
}
</script>

<style scoped lang="scss">
.tool-example {
	max-width: 720px;
	padding-inline-start: calc(var(--default-grid-baseline) * 3);
	border-inline-start: 2px solid var(--color-border);
	color: var(--color-main-text);

	&__title {
		color: var(--color-text-maxcontrast);
		font-weight: bold;
	}

	&__pairs {
		display: grid;
		grid-template-columns: max-content 1fr;
		gap: var(--default-grid-baseline) calc(var(--default-grid-baseline) * 3);
		margin: var(--default-grid-baseline) 0;
		padding: 0;

		// reset the server's global dt and dd styles
		dt,
		dd {
			width: auto;
			padding: 0;
			text-align: start;
		}

		dt {
			color: var(--color-text-maxcontrast);
		}
	}

	:deep(.button-vue) {
		margin-inline-start: calc(var(--default-grid-baseline) * -2);
	}

	:deep(.button-vue__icon) {
		color: var(--color-text-maxcontrast);
	}

	:deep(.button-vue:hover .button-vue__icon),
	:deep(.button-vue:focus-visible .button-vue__icon) {
		color: var(--color-main-text);
	}
}
</style>
