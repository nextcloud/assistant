<!--
  - SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="translate-form">
		<div class="translate-form__columns">
			<TaskTypeField
				field-key="origin_language"
				:field="translateTaskType.inputShape.origin_language"
				:value="inputs?.origin_language ?? null"
				:options="translateTaskType.inputShapeEnumValues.origin_language"
				:is-output="false"
				@update:value="onValueChange('origin_language', $event)" />
			<TaskTypeField
				field-key="target_language"
				:field="translateTaskType.inputShape.target_language"
				:value="inputs?.target_language ?? null"
				:options="translateTaskType.inputShapeEnumValues.target_language"
				:is-output="false"
				@update:value="onValueChange('target_language', $event)" />
			<TaskTypeField
				field-key="input"
				:field="translateTaskType.inputShape.input"
				:value="inputs?.input ?? null"
				:is-output="false"
				@submit="$emit('submit', $event)"
				@update:value="onValueChange('input', $event)" />
			<div class="translate-form__result"
				:class="{ 'translate-form__result--empty': !showOutput }"
				role="region"
				:aria-label="translateTaskType.outputShape.output.name">
				<TaskTypeField v-if="showOutput"
					field-key="output"
					:field="translateTaskType.outputShape.output"
					:value="outputs?.output ?? null"
					:is-output="true"
					@update:value="onOutputValueChange('output', $event)" />
				<p v-else>
					{{ t('assistant', 'The translated text') }}
				</p>
				<NcNoteCard v-if="outputEqualsInput" type="warning">
					{{ t('assistant', 'The task ran successfully but the result is identical to the input.') }}
				</NcNoteCard>
				<p v-else-if="hasInitialOutput" class="translate-form__note">
					{{ t('assistant', 'AI can make mistakes. Always double-check the output.') }}
				</p>
			</div>
		</div>
		<TaskTypeFields
			:is-output="false"
			:shape="{}"
			:optional-shape="translateTaskType.optionalInputShape ?? null"
			:optional-shape-options="translateTaskType.optionalInputShapeEnumValues ?? null"
			:values="inputs"
			:show-advanced="showAdvanced"
			@update:values="$emit('update:inputs', $event)">
			<template #actions>
				<slot name="actions" />
			</template>
		</TaskTypeFields>
	</div>
</template>

<script>
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'

import TaskTypeField from '../fields/TaskTypeField.vue'
import TaskTypeFields from '../fields/TaskTypeFields.vue'

export default {
	name: 'TranslateForm',

	components: {
		NcNoteCard,
		TaskTypeField,
		TaskTypeFields,
	},

	props: {
		translateTaskId: {
			type: [Number, null],
			default: null,
		},
		translateTaskType: {
			type: Object,
			required: true,
		},
		inputs: {
			type: [Object, null],
			default: null,
		},
		outputs: {
			type: [Object, null],
			default: null,
		},
		showAdvanced: {
			type: Boolean,
			default: false,
		},
	},

	emits: [
		'submit',
		'update:inputs',
		'update:outputs',
	],

	data() {
		return {
			// the editor stays when the user empties it to write something else
			outputEdited: false,
		}
	},

	computed: {
		outputEqualsInput() {
			if (typeof this.inputs?.input === 'string' && typeof this.outputs?.output === 'string') {
				return this.hasInitialOutput && this.outputs.output?.trim() === this.inputs.input?.trim()
			}
			return false
		},
		hasInitialOutput() {
			return !!this.outputs?.output?.trim()
		},
		showOutput() {
			return this.hasInitialOutput || (this.outputEdited && typeof this.outputs?.output === 'string')
		},
	},

	watch: {
		outputs(newValue) {
			if (typeof newValue?.output !== 'string') {
				this.outputEdited = false
			}
		},
		translateTaskType() {
			console.debug('[assistant] watch translateTaskType', this.translateTaskType, this.translateTaskTypeId)
			this.setDefaultValues(true)
		},
	},

	mounted() {
		console.debug('[assistant] mounted TranslateForm', this.translateTaskId, this.translateTaskType)
		// don't set the default values if there is a loaded task (initial or from history)
		if (this.translateTaskId === null) {
			this.setDefaultValues(false)
		}
	},

	methods: {
		onValueChange(key, value) {
			const newValues = {
				...this.inputs,
				[key]: value,
			}
			console.debug('[assistant] translate field value change', newValues)
			this.$emit('update:inputs', newValues)
		},
		onOutputValueChange(key, value) {
			this.outputEdited = true
			const newValues = {
				...this.outputs,
				[key]: value,
			}
			console.debug('[assistant] translate output field value change', newValues)
			this.$emit('update:outputs', newValues)
		},
		setDefaultValues(clear = true) {
			console.debug('[assistant] set translate default values', this.translateTaskType?.inputShapeDefaults, this.translateTaskType?.optionalInputShapeDefaults)
			const inputs = clear
				? {}
				: {
						...this.inputs,
					}
			// set default values
			if (this.translateTaskType.inputShapeDefaults) {
				Object.keys(this.translateTaskType.inputShapeDefaults).forEach(key => {
					if (this.translateTaskType.inputShapeDefaults[key]) {
						inputs[key] = this.translateTaskType.inputShapeDefaults[key]
					}
				})
			}
			if (this.translateTaskType.optionalInputShapeDefaults) {
				Object.keys(this.translateTaskType.optionalInputShapeDefaults).forEach(key => {
					if (this.translateTaskType.optionalInputShapeDefaults[key]) {
						inputs[key] = this.translateTaskType.optionalInputShapeDefaults[key]
					}
				})
			}
			this.$emit('update:inputs', inputs)
		},
	},
}
</script>

<style lang="scss" scoped>
.translate-form {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 4);

	&__columns {
		display: grid;
		grid-template-columns: repeat(2, minmax(0, 1fr));
		gap: calc(var(--default-grid-baseline) * 4) calc(var(--default-grid-baseline) * 3);
	}

	&__result {
		box-sizing: border-box;
		padding: calc(var(--default-grid-baseline) * 2) calc(var(--default-grid-baseline) * 3);
		border: 1px solid var(--color-border-dark);
		border-radius: var(--border-radius-element);

		&--empty,
		.translate-form__note {
			color: var(--color-text-maxcontrast);
		}
	}

	&__note {
		margin-top: calc(var(--default-grid-baseline) * 2);
		font-size: var(--font-size-small, 13px);
	}
}

@container (max-width: 560px) {
	.translate-form__columns {
		grid-template-columns: minmax(0, 1fr);
	}
}
</style>
