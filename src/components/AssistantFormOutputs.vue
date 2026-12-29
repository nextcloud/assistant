<!--
  - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="output">
		<ContextChatOutputForm v-if="selectedTaskTypeId === 'context_chat:context_chat'"
			class="output-fields"
			:output-shape="selectedTaskType.outputShape"
			:output="outputs" />
		<ContextChatSearchOutputForm v-else-if="selectedTaskTypeId === 'context_chat:context_chat_search'"
			class="output-fields"
			:output-shape="selectedTaskType.outputShape"
			:output="outputs" />
		<TaskTypeFields v-else
			class="output-fields"
			:is-output="true"
			:shape="selectedTaskType.outputShape"
			:optional-shape="selectedTaskType.optionalOutputShape ?? null"
			:shape-options="selectedTaskType.outputShapeEnumValues ?? null"
			:optional-shape-options="selectedTaskType.optionalOutputShapeEnumValues ?? null"
			:values="outputs"
			:show-advanced="showAdvanced"
			:can-improve-output="canImproveOutput"
			@update:values="$emit('update:outputs', $event)"
			@improve="$emit('improve', $event)">
			<template #actions>
				<slot name="actions" />
			</template>
		</TaskTypeFields>
		<div v-if="isContextChat" class="output-actions">
			<slot name="actions" />
		</div>
		<NcNoteCard v-if="outputEqualsInput"
			class="warning-note"
			type="warning">
			{{ t('assistant', 'The task ran successfully but the result is identical to the input.') }}
		</NcNoteCard>
		<p v-else-if="hasInitialOutput" class="ai-note">
			{{ t('assistant', 'AI can make mistakes. Always double-check the output.') }}
		</p>
	</div>
</template>

<script>
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'

import ContextChatOutputForm from './ContextChat/ContextChatOutputForm.vue'
import ContextChatSearchOutputForm from './ContextChat/ContextChatSearchOutputForm.vue'
import TaskTypeFields from './fields/TaskTypeFields.vue'

export default {
	name: 'AssistantFormOutputs',

	components: {
		ContextChatOutputForm,
		ContextChatSearchOutputForm,
		TaskTypeFields,
		NcNoteCard,
	},

	props: {
		inputs: {
			type: Object,
			default: () => {},
		},
		outputs: {
			type: Object,
			default: () => {},
		},
		selectedTaskType: {
			type: [Object, null],
			default: null,
		},
		showAdvanced: {
			type: Boolean,
			default: false,
		},
		canImproveOutput: {
			type: Boolean,
			default: false,
		},
	},

	emits: [
		'update:outputs',
		'improve',
	],

	computed: {
		selectedTaskTypeId() {
			return this.selectedTaskType?.id ?? null
		},
		isContextChat() {
			return ['context_chat:context_chat', 'context_chat:context_chat_search'].includes(this.selectedTaskTypeId)
		},
		outputEqualsInput() {
			if (typeof this.inputs?.input === 'string' && typeof this.outputs?.output === 'string') {
				return this.hasInitialOutput && this.outputs.output?.trim() === this.inputs.input?.trim()
			}
			return false
		},
		hasInitialOutput() {
			return Object.keys(this.outputs).filter(key => typeof this.outputs[key] !== 'undefined').length
		},
	},
}

</script>

<style lang="scss" scoped>
.output {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 3);

	.output-actions {
		display: flex;
		flex-wrap: wrap;
		gap: calc(var(--default-grid-baseline) * 2);
	}

	.ai-note {
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small, 13px);
	}
}
</style>
