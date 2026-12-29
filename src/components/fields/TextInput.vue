<!--
  - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="text-input" :class="{ 'text-input--output': isOutput }">
		<div class="text-input__frame">
			<NcRichText
				v-if="isOutput && hasValue && !isEditing"
				ref="richText"
				class="rendered-output"
				:title="t('assistant', 'Double-click to edit')"
				:text="value ?? ''"
				:use-extended-markdown="true"
				:autolink="true"
				@dblclick="enterEditMode" />
			<PlainTextEditor
				v-else
				:id="id"
				ref="input"
				:label="label"
				:model-value="value ?? ''"
				:link-autocomplete="false"
				:multiline="isMobile"
				:maxlength="maxLength"
				class="editable-input"
				:placeholder="placeholder"
				:title="title"
				@submit="hasValue && $emit('submit', $event)"
				@update:model-value="$emit('update:value', $event)"
				@blur="onEditableBlur" />
			<NcButton v-if="!isOutput && showChooseButton"
				class="choose-file-button"
				variant="tertiary"
				@click="onChooseFile">
				<template #icon>
					<FileDocumentOutlineIcon :size="20" />
				</template>
				{{ hasValue ? t('assistant', 'Replace with file') : t('assistant', 'Choose file') }}
			</NcButton>
		</div>
		<p v-if="limitLabel" class="text-input__limit" role="alert">
			{{ limitLabel }}
		</p>
		<div v-if="isOutput && !streaming() && (hasValue || $slots.actions)"
			class="output-buttons">
			<NcButton v-if="hasValue"
				class="copy-button"
				variant="secondary"
				:title="t('assistant', 'Copy output')"
				@click="onCopy">
				<template #icon>
					<ClipboardCheckOutlineIcon v-if="copied" :size="20" />
					<ContentCopyIcon v-else :size="20" />
				</template>
				{{ t('assistant', 'Copy') }}
			</NcButton>
			<NcButton v-if="hasValue && canImproveOutput"
				class="improve-button"
				variant="tertiary"
				:title="t('assistant', 'Improve with new instructions')"
				@click="$emit('improve', formattedValue)">
				<template #icon>
					<WrenchOutlineIcon :size="20" />
				</template>
				{{ t('assistant', 'Improve') }}
			</NcButton>
			<slot name="actions" />
		</div>
	</div>
</template>

<script>
import FileDocumentOutlineIcon from 'vue-material-design-icons/FileDocumentOutline.vue'
import ClipboardCheckOutlineIcon from 'vue-material-design-icons/ClipboardCheckOutline.vue'
import WrenchOutlineIcon from 'vue-material-design-icons/WrenchOutline.vue'
import ContentCopyIcon from 'vue-material-design-icons/ContentCopy.vue'

import NcButton from '@nextcloud/vue/components/NcButton'
import { NcRichText } from '@nextcloud/vue/components/NcRichText'

import PlainTextEditor from './PlainTextEditor.vue'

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
		NcRichText,
		NcButton,
		PlainTextEditor,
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
		value() {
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
			if (!this.isOutput || !this.isEditing) {
				return
			}
			const leaveEditMode = () => {
				this.isEditing = false
			}
			// The rendered text can have another height than the editor. While the mouse button is down, wait
			// until the click is over: what is being clicked would move away and miss the click.
			if (document.querySelector(':active') !== null) {
				const afterClick = () => setTimeout(leaveEditMode)
				window.addEventListener('pointerup', afterClick, { once: true })
				window.addEventListener('pointercancel', afterClick, { once: true })
			} else {
				leaveEditMode()
			}
		},
	},
}
</script>

<style lang="scss">
.text-input {
	.text-input__frame {
		display: flex;
		flex-direction: column;
		height: 100%;
		border-radius: var(--border-radius-element);
	}

	.choose-file-button {
		align-self: flex-start;
		margin: var(--default-grid-baseline);
	}

	&__limit {
		color: var(--color-text-error, var(--color-error-text));
	}

	.output-buttons {
		display: flex;
		flex-wrap: wrap;
		gap: calc(var(--default-grid-baseline) * 2);
		margin-top: calc(var(--default-grid-baseline) * 3);
	}

	.rendered-output {
		overflow-wrap: anywhere;
	}

	// the frame is the border of the editor and of the button below its text
	&:not(.text-input--output) .text-input__frame {
		box-shadow: inset 0 0 0 1px var(--color-border-maxcontrast);

		&:focus-within:has([contenteditable]:focus) {
			box-shadow: inset 0 0 0 2px var(--color-main-text);
		}

		.editable-input {
			flex-grow: 1;
		}

		.rich-contenteditable__input {
			min-height: calc(var(--default-clickable-area) * 2);
			max-height: 35vh;
			margin-top: 0;
			border-color: transparent !important;
			box-shadow: none !important;
			background: none;

			// the label stays on the frame, so the example stays readable next to it
			&--empty::before {
				content: attr(aria-placeholder);
				position: absolute;
				inset-inline: calc(var(--default-grid-baseline) * 3);
				width: auto;
				color: var(--color-text-maxcontrast);
				white-space: normal;
			}

			+ .rich-contenteditable__label {
				inset-block-start: -10px;
				margin-inline: 9px;
				padding-inline: 5px;
				border-radius: var(--default-grid-baseline) var(--default-grid-baseline) 0 0;
				background-color: var(--color-main-background);
				font-size: 13px;
				font-weight: var(--font-weight-element, 500);
				line-height: 1.5;
			}
		}
	}
}
</style>
