<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcRichContenteditable
		ref="editor"
		:model-value="editorValue"
		@update:model-value="onEditorUpdate" />
</template>

<script>
import NcRichContenteditable from '@nextcloud/vue/components/NcRichContenteditable'

import { richEditorHtmlToText } from '../../utils.js'

/**
 * NcRichContenteditable with a model value that is the text as typed instead of its HTML.
 * Other props, attributes and listeners are passed on to NcRichContenteditable.
 */
export default {
	name: 'PlainTextEditor',

	components: {
		NcRichContenteditable,
	},

	props: {
		modelValue: {
			type: String,
			default: '',
		},
	},

	emits: [
		'update:modelValue',
	],

	data() {
		return {
			editorRawValue: null,
			editorTextValue: null,
			editableMissingWarned: false,
		}
	},

	computed: {
		editorValue() {
			if (this.editorTextValue !== null && (this.modelValue ?? '').trim() === this.editorTextValue.trim()) {
				return this.editorRawValue
			}
			// NcRichContenteditable un-escapes &amp; when rendering, so a literal "&lt;" would show as "<"
			// FIXME upstream: https://github.com/nextcloud-libraries/nextcloud-vue/issues/4492
			// Remove together with richEditorHtmlToText once fixed, or every "&" would show as "&amp;"
			// The editor's maxlength hint and its Enter to submit count this escaped string; the limits that
			// the parent components apply count the decoded value
			return (this.modelValue ?? '').replace(/&/g, '&amp;')
		},
	},

	watch: {
		modelValue(newValue) {
			// The editor's own value is only echoed back while modelValue still answers its last update
			if (this.editorTextValue !== null && (newValue ?? '').trim() !== this.editorTextValue.trim()) {
				this.editorRawValue = null
				this.editorTextValue = null
			}
		},
	},

	methods: {
		focus() {
			this.$refs.editor?.focus()
		},
		onEditorUpdate(rawValue) {
			const editable = this.$refs.editor?.$refs?.contenteditable
				?? this.$refs.editor?.$el?.querySelector?.('[contenteditable]')
			if (!editable && !this.editableMissingWarned) {
				this.editableMissingWarned = true
				console.warn('[Assistant] Editable element of NcRichContenteditable not found, HTML entities in the value are not decoded')
			}
			const text = editable ? richEditorHtmlToText(editable.innerHTML) : rawValue
			this.editorRawValue = rawValue
			this.editorTextValue = text
			this.$emit('update:modelValue', text)
		},
	},
}
</script>
