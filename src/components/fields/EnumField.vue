<!--
  - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="enum-field">
		<NcSelect
			:id="'input-' + fieldKey"
			:model-value="selectValue"
			class="enum-field-input"
			:options="options"
			:clearable="true"
			label="name"
			:input-label="field.name"
			:title="field.description"
			:placeholder="field.placeholder ?? (field.description || t('assistant', 'Choose a value'))"
			:no-wrap="false"
			@update:model-value="onUpdateValue" />
	</div>
</template>

<script>
import NcSelect from '@nextcloud/vue/components/NcSelect'

export default {
	name: 'EnumField',

	components: {
		NcSelect,
	},

	props: {
		fieldKey: {
			type: String,
			required: true,
		},
		value: {
			type: [String, null],
			default: null,
		},
		field: {
			type: Object,
			required: true,
		},
		options: {
			type: Array,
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
		selectValue() {
			return this.options.find(option => option.value === this.value)
		},
	},

	watch: {
	},

	mounted() {
	},

	methods: {
		onUpdateValue(newValue) {
			if (newValue === null) {
				this.$emit('update:value', undefined)
			} else {
				this.$emit('update:value', newValue.value)
			}
		},
	},
}
</script>

<style lang="scss">
.enum-field .enum-field-input {
	width: 100%;
	min-width: 0 !important;
	margin: 0 !important;
}
</style>
