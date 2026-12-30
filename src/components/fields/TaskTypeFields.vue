<!--
  - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="task-type-fields">
		<TaskTypeField v-for="(field, key) in shape"
			:key="'shape' + key"
			:class="{ 'field--short': isShortField(field) }"
			:field-key="key"
			:field="field"
			:value="values?.[key] ?? null"
			:options="getInputFieldOptions(field, key)"
			:is-output="isOutput"
			:task-type-id="taskTypeId"
			:can-improve-output="canImproveOutput"
			@submit="onSubmit"
			@update:value="onValueChange(key, $event)"
			@improve="$emit('improve', $event)">
			<template v-if="hasActionsInField" #actions>
				<slot name="actions" />
			</template>
		</TaskTypeField>
		<slot v-if="!hasActionsInField" name="actions" />
		<div v-if="showAdvanced && hasOptionalShape && Object.keys(describedOptionalShape).length > 0"
			class="advanced">
			<div v-for="(field, key) in describedOptionalShape"
				:key="'shape' + key"
				class="advanced__field">
				<h4 v-if="isOutput" class="advanced__title">
					{{ field.name }}
				</h4>
				<TaskTypeField
					:field-key="key"
					:field="field"
					:value="values?.[key] ?? null"
					:options="getOptionalInputFieldOptions(field, key)"
					:is-output="isOutput"
					:task-type-id="taskTypeId"
					:can-improve-output="canImproveOutput"
					@update:value="onValueChange(key, $event)"
					@improve="$emit('improve', $event)" />
				<p v-if="!isOutput && field.description" class="advanced__description">
					{{ field.description }}
				</p>
			</div>
		</div>
	</div>
</template>

<script>
import TaskTypeField from './TaskTypeField.vue'

import { SHAPE_TYPE_NAMES } from '../../constants.js'

export default {
	name: 'TaskTypeFields',

	components: {
		TaskTypeField,
	},

	props: {
		values: {
			type: [Object, null],
			default: null,
		},
		shape: {
			type: Object,
			required: true,
		},
		optionalShape: {
			type: [Object, Array, null],
			default: () => {},
		},
		shapeOptions: {
			type: [Object, Array, null],
			default: null,
		},
		optionalShapeOptions: {
			type: [Object, Array, null],
			default: null,
		},
		isOutput: {
			type: Boolean,
			required: true,
		},
		showAdvanced: {
			type: Boolean,
			default: false,
		},
		canImproveOutput: {
			type: Boolean,
			default: false,
		},
		taskTypeId: {
			type: [String, null],
			default: null,
		},
	},

	emits: [
		'submit',
		'update:values',
		'improve',
	],

	data() {
		return {
			// the optional results the user changed: they stay, also when they are emptied to write something else
			editedKeys: [],
		}
	},

	computed: {
		hasOptionalShape() {
			return this.optionalShape !== null
				&& !Array.isArray(this.optionalShape)
				&& Object.keys(this.optionalShape).length > 0
		},
		/**
		 * Optional fields show their description below the field, so it stays readable once there is a value
		 */
		describedOptionalShape() {
			return Object.fromEntries(Object.entries(this.optionalShape)
				// a result that the provider did not send has nothing to show or to edit
				.filter(([key]) => !this.isOutput || this.editedKeys.includes(key) || ![undefined, null, ''].includes(this.values?.[key]))
				.map(([key, field]) => [key, { ...field, placeholder: field.placeholder ?? '' }]))
		},
		/**
		 * A single text result has its own row of buttons, the other actions belong there too
		 */
		hasActionsInField() {
			const fields = Object.values(this.shape)
			return this.isOutput && fields.length === 1 && fields[0].type === SHAPE_TYPE_NAMES.Text
		},
	},

	watch: {
	},

	mounted() {
	},

	methods: {
		isShortField(field) {
			return !this.isOutput && [SHAPE_TYPE_NAMES.Enum, SHAPE_TYPE_NAMES.Number].includes(field.type)
		},
		getInputFieldOptions(field, key) {
			if (field.type === 'Enum'
				&& this.shapeOptions !== null
				&& !Array.isArray(this.shapeOptions)
				&& this.shapeOptions[key]) {
				return this.shapeOptions[key]
			}
			return undefined
		},
		getOptionalInputFieldOptions(field, key) {
			if (field.type === 'Enum'
				&& this.optionalShapeOptions !== null
				&& !Array.isArray(this.optionalShapeOptions)
				&& this.optionalShapeOptions[key]) {
				return this.optionalShapeOptions[key]
			}
			return undefined
		},
		onSubmit(event) {
			console.debug('[assistant] field value submitted', event)
			this.$emit('submit', event)
		},
		onValueChange(key, value) {
			if (this.isOutput && !this.editedKeys.includes(key)) {
				this.editedKeys.push(key)
			}
			const newValues = {
				...this.values,
				[key]: value,
			}
			console.debug('[assistant] field value change', newValues)
			this.$emit('update:values', newValues)
		},
	},
}
</script>

<style lang="scss">
.task-type-fields {
	display: flex;
	flex-wrap: wrap;
	// lets a short field and the submit button share a row
	align-items: flex-end;
	gap: calc(var(--default-grid-baseline) * 4) calc(var(--default-grid-baseline) * 3);

	> .field {
		flex: 1 1 100%;
		min-width: 0;

		&--short {
			flex-basis: 140px;
		}
	}

	.advanced {
		display: flex;
		flex: 1 1 100%;
		flex-direction: column;
		gap: calc(var(--default-grid-baseline) * 4);
		min-width: 0;

		&__title {
			margin: 0 0 var(--default-grid-baseline);
			font-size: inherit;
			font-weight: bold;
		}

		&__description {
			margin-top: var(--default-grid-baseline);
			color: var(--color-text-maxcontrast);
			font-size: var(--font-size-small, 13px);
		}
	}
}
</style>
