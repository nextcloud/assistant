<!--
  - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="number-field">
		<NcInputField
			:id="'input-' + fieldKey"
			:model-value="value ?? ''"
			class="number-input-field"
			type="text"
			inputmode="decimal"
			:label="field.name"
			:title="field.description"
			:placeholder="field.placeholder ?? (field.description || t('assistant', 'Type some number'))"
			:error="!isValid"
			:helper-text="isValid ? '' : t('assistant', 'The current value is not a number')"
			@update:model-value="onUpdateValue" />
	</div>
</template>

<script>
import NcInputField from '@nextcloud/vue/components/NcInputField'

export default {
	name: 'NumberField',

	components: {
		NcInputField,
	},

	props: {
		fieldKey: {
			type: String,
			required: true,
		},
		value: {
			type: [String, Number, null],
			default: null,
		},
		field: {
			type: Object,
			required: true,
		},
	},

	emits: [
		'update:value',
	],

	data() {
		return {
		}
	},

	computed: {
		isValid() {
			return this.value === null || this.value === '' || typeof this.value === 'number'
		},
	},

	watch: {
	},

	mounted() {
	},

	methods: {
		onUpdateValue(value) {
			// the whole text has to be a number: "2abc" is an error, not 2
			const numberValue = Number(value)
			const isNumber = String(value).trim() !== '' && Number.isFinite(numberValue)
			this.$emit('update:value', isNumber ? numberValue : value)
		},
	},
}
</script>
