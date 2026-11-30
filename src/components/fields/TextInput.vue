<!--
  - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="text-input">
		<label :for="id">
			{{ label }}
			<br v-if="limitLabel">
			{{ limitLabel ?? '' }}
		</label>
		<NcRichText
			v-if="isOutput && hasValue && !isEditing"
			ref="richText"
			class="rendered-output output-wrapper"
			:class="{ streaming: isOutput && streaming() }"
			:title="t('assistant', 'Double-click to edit')"
			:text="value ?? ''"
			:use-extended-markdown="true"
			:autolink="true"
			@dblclick="enterEditMode" />
		<NcRichContenteditable
			v-else
			:id="id"
			ref="input"
			:model-value="editorValue"
			:link-autocomplete="false"
			:multiline="isMobile"
			:maxlength="maxLength"
			class="editable-input"
			:class="{ shadowed: isOutput, streaming: isOutput && streaming() }"
			:placeholder="placeholder"
			:title="title"
			@submit="hasValue && $emit('submit', $event)"
			@update:model-value="onEditorUpdate"
			@blur="onEditableBlur" />
		<div v-if="isOutput && hasValue"
			class="output-buttons">
			<NcButton v-if="!streaming() && canImproveOutput"
				class="improve-button"
				variant="secondary"
				:title="t('assistant', 'Improve with new instructions')"
				@click="$emit('improve', formattedValue)">
				<template #icon>
					<WrenchOutlineIcon size="20" />
				</template>
				{{ t('assistant', 'Improve this text') }}
			</NcButton>
			<NcButton
				class="copy-button"
				variant="secondary"
				:title="t('assistant', 'Copy output')"
				@click="onCopy">
				<template #icon>
					<NcLoadingIcon v-if="streaming()" size="20" />
					<ClipboardCheckOutlineIcon v-else-if="copied" size="20" />
					<ContentCopyIcon v-else size="20" />
				</template>
				<span v-if="streaming()">
					{{ t('assistant', 'Getting results…') }}
				</span>
				<span v-else>
					{{ t('assistant', 'Copy') }}
				</span>
			</NcButton>
		</div>
		<NcButton v-if="!isOutput && !hasValue && showChooseButton"
			class="choose-file-button"
			variant="secondary"
			@click="onChooseFile">
			<template #icon>
				<FileDocumentOutlineIcon />
			</template>
			{{ t('assistant', 'Choose file') }}
		</NcButton>
	</div>
</template>

<script>
import FileDocumentOutlineIcon from 'vue-material-design-icons/FileDocumentOutline.vue'
import ClipboardCheckOutlineIcon from 'vue-material-design-icons/ClipboardCheckOutline.vue'
import WrenchOutlineIcon from 'vue-material-design-icons/WrenchOutline.vue'
import ContentCopyIcon from 'vue-material-design-icons/ContentCopy.vue'

import NcButton from '@nextcloud/vue/components/NcButton'
import NcRichContenteditable from '@nextcloud/vue/components/NcRichContenteditable'
import { NcLoadingIcon } from '@nextcloud/vue'
import { NcRichText } from '@nextcloud/vue/components/NcRichText'

import isMobile from '../../mixins/isMobile.js'

import axios from '@nextcloud/axios'
import { getFilePickerBuilder, showError } from '@nextcloud/dialogs'
import { generateOcsUrl } from '@nextcloud/router'
import { VALID_TEXT_MIME_TYPES, MAX_TEXT_INPUT_LENGTH } from '../../constants.js'

const picker = (callback, target) => getFilePickerBuilder(t('assistant', 'Choose a text file'))
	.setMimeTypeFilter(VALID_TEXT_MIME_TYPES)
	.setMultiSelect(false)
	.allowDirectories(false)
	.addButton({
		id: 'choose-input-file',
		label: t('assistant', 'Choose'),
		variant: 'primary',
		callback: callback(target),
	})
	.build()

export default {
	name: 'TextInput',

	components: {
		NcRichContenteditable,
		NcRichText,
		NcButton,
		NcLoadingIcon,
		FileDocumentOutlineIcon,
		ClipboardCheckOutlineIcon,
		ContentCopyIcon,
		WrenchOutlineIcon,
	},

	mixins: [
		isMobile,
	],

	inject: ['streaming'],

	props: {
		id: {
			type: String,
			default: 'noid',
		},
		value: {
			type: String,
			default: '',
		},
		label: {
			type: String,
			default: '',
		},
		placeholder: {
			type: String,
			default: '',
		},
		title: {
			type: String,
			default: '',
		},
		isOutput: {
			type: Boolean,
			default: false,
		},
		showChooseButton: {
			type: Boolean,
			default: true,
		},
		canImproveOutput: {
			type: Boolean,
			default: false,
		},
	},

	emits: [
		'submit',
		'update:value',
		'improve',
	],

	data() {
		return {
			copied: false,
			isEditing: false,
			maxLength: MAX_TEXT_INPUT_LENGTH,
			// The text NcRichContenteditable is given. Only a value the parent sets changes it: given
			// its own text back, the editor renders its content again and loses the caret
			editorValue: this.value ?? '',
			// Last text emitted to the parent, to tell it apart from a new value when passed back
			emittedValue: null,
		}
	},

	computed: {
		formattedValue() {
			if (this.value) {
				return this.value.trim()
			}
			return ''
		},
		hasValue() {
			return this.formattedValue !== ''
		},
		limitLabel() {
			const length = this.value?.length ?? 0
			return length > this.maxLength
				? t('assistant', 'Warning: The input text exceeds the maximum length of {limit} characters (currently {length}).', { length, limit: this.maxLength })
				: undefined
		},
	},

	watch: {
		value(newValue) {
			// The parent passes the emitted text back as it is or trimmed: neither is a new value
			const emitted = this.emittedValue
			if (emitted === null || (newValue !== emitted && newValue !== emitted.trim())) {
				// Text was typed since the editor was given its value: given that value again, its model would
				// not change, so its content is set here as the editor does it for a changed model
				const next = newValue ?? ''
				const givenAgain = emitted !== null && next === this.editorValue
				this.editorValue = next
				this.emittedValue = null
				if (givenAgain) {
					this.$refs.input?.updateContent(next)
				}
			}
			if (!this.streaming()) {
				return
			}
			this.$nextTick(() => {
				const scrollableArea = this.$refs.input?.$el?.querySelector('#' + this.id)
				if (scrollableArea) {
					scrollableArea.scrollTo(0, scrollableArea.scrollHeight)
				}
				const richText = this.$refs.richText?.$el
				if (richText) {
					richText.scrollTo(0, richText.scrollHeight)
				}
			})
		},
	},

	mounted() {
	},

	methods: {
		onEditorUpdate() {
			// NcRichContenteditable reports its content as HTML-ish text (a typed "<" is reported
			// as "&lt;"): the text as typed is the editable element's own text
			this.emittedValue = this.$refs.input.$el.querySelector('[contenteditable]').innerText
			this.$emit('update:value', this.emittedValue)
		},
		async onChooseFile() {
			await picker(this.parseChosenFile).pick()
		},
		parseChosenFile() {
			return (nodes) => {
				if (!nodes || nodes.length === 0 || !nodes[0].path) {
					showError(t('assistant', 'No file selected'))
					return
				}

				const url = generateOcsUrl('/apps/assistant/api/v1/parse-file')
				axios.post(url, {
					filePath: nodes[0].path,
				}).then((response) => {
					const data = response.data?.ocs?.data
					if (data?.parsedText === undefined) {
						showError(t('assistant', 'Unexpected response from text parser'))
						return
					}

					this.$emit('update:value', data?.parsedText)
				}).catch((error) => {
					console.error(error)
					showError(t('assistant', 'Could not parse file'))
				})
			}
		},
		async onCopy() {
			try {
				await navigator.clipboard.writeText(this.formattedValue)
				this.copied = true
				setTimeout(() => {
					this.copied = false
				}, 5000)
			} catch (error) {
				console.error(error)
				showError(t('assistant', 'Result could not be copied to clipboard'))
			}
		},
		enterEditMode() {
			if (!this.isOutput) {
				return
			}
			// The editor is created from the value as it is now: text typed in it that the parent
			// passed back is in the value, not in editorValue
			this.editorValue = this.value ?? ''
			this.isEditing = true
			this.$nextTick(() => {
				const ref = this.$refs.input
				if (!ref) {
					return
				}
				if (typeof ref.focus === 'function') {
					ref.focus()
					return
				}
				const el = ref.$el
				if (!el) {
					return
				}
				if (typeof el.focus === 'function') {
					el.focus()
					return
				}
				const editable = el.querySelector?.('[contenteditable]')
				if (editable && typeof editable.focus === 'function') {
					editable.focus()
				}
			})
		},
		onEditableBlur() {
			if (this.isOutput && this.isEditing) {
				this.isEditing = false
			}
		},
	},
}
</script>

<style lang="scss">
.choose-file-button {
	right: 2px;
	left: unset;
}

body[dir="rtl"] .choose-file-button {
	left: 2px;
	right: unset;
}

body[dir="rtl"] .output-buttons {
	left: 4px;
	right: unset;
}

.text-input {
	position: relative;

	.output-buttons,
	.choose-file-button {
		position: absolute !important;
	}

	.output-buttons {
		bottom: 4px;
		right: 4px;
		display: flex;
		gap: 4px;
	}

	.choose-file-button {
		bottom: 2px;
	}

	.output-wrapper {
		display: block !important;
		box-sizing: border-box !important;
		border: 2px solid var(--color-primary-element) !important;
		border-radius: var(--border-radius-large) !important;
		padding: 8px !important;
		padding-bottom: 42px !important;
		min-height: calc(var(--default-clickable-area) * 3 + 4px);
		max-height: 35vh !important;
		overflow-y: auto !important;
		.rendered-output, .rendered-output * {
			cursor: text;
		}
	}

	.rich-contenteditable__input {
		min-height: calc(var(--default-clickable-area) * 3 + 4px);
		padding-top: 5px !important;
		padding-bottom: 4px !important;
	}
	.shadowed .rich-contenteditable__input {
		border: 2px solid var(--color-primary-element);
		padding-bottom: 38px !important;
		max-height: 35vh !important;
	}
	.shadowed.streaming .rich-contenteditable__input {
		animation: pulse 2s infinite;
	}
	.output-wrapper.streaming {
		animation: pulse 2s infinite;
	}
	@media (prefers-reduced-motion: reduce) {
		.shadowed.streaming .rich-contenteditable__input {
			animation: none;
		}
		.output-wrapper.streaming {
			animation: none;
		}
	}
}

@keyframes pulse {
	0% {
		box-shadow: 0 0 0 0px rgba(128, 128, 128, 0.7);
	}
	70% {
		box-shadow: 0 0 0 14px rgba(128, 128, 128, 0);
	}
	100% {
		box-shadow: 0 0 0 0px rgba(128, 128, 128, 0);
	}
}
</style>
