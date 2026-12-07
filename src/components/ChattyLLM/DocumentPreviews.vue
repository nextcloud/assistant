<!--
  - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<ul class="document-previews" :aria-label="t('assistant', 'Attached files')">
		<li v-for="file in files"
			:key="file.id"
			class="document-previews__item">
			<img class="document-previews__thumbnail"
				:src="previewUrl(file.id)"
				alt="">
			<span class="document-previews__name" :title="fileName(file)">
				{{ fileName(file) }}
			</span>
			<NcButton class="document-previews__delete"
				variant="tertiary"
				size="small"
				:aria-label="t('assistant', 'Remove {fileName}', { fileName: fileName(file) })"
				:title="t('assistant', 'Remove {fileName}', { fileName: fileName(file) })"
				@click="$emit('delete', file.id)">
				<template #icon>
					<NcIconSvgWrapper :svg="closeSvg" :size="20" />
				</template>
			</NcButton>
		</li>
		<li v-for="upload in uploads"
			:key="upload.key"
			class="document-previews__item document-previews__item--uploading">
			<span class="document-previews__thumbnail">
				<NcLoadingIcon :size="20" />
			</span>
			<span class="document-previews__name" :title="upload.name">
				{{ t('assistant', 'Uploading {fileName}…', { fileName: upload.name }) }}
			</span>
		</li>
	</ul>
</template>

<script>
import CloseSvg from '@material-symbols/svg-700/outlined/close.svg?raw'

import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'

import axios from '@nextcloud/axios'
import { generateOcsUrl, generateUrl } from '@nextcloud/router'

export default {
	name: 'DocumentPreviews',

	components: {
		NcButton,
		NcIconSvgWrapper,
		NcLoadingIcon,
	},

	props: {
		/**
		 * The attached files: { id: number, name: string|null }
		 * The name is fetched from the server when it is not known
		 */
		files: {
			type: Array,
			required: true,
		},
		/**
		 * The files that are being uploaded: { key: string, name: string }
		 */
		uploads: {
			type: Array,
			default: () => [],
		},
	},

	emits: [
		'delete',
	],

	data() {
		return {
			closeSvg: CloseSvg,
			fetchedNames: {},
		}
	},

	watch: {
		files: {
			immediate: true,
			handler(files) {
				files.filter(file => !file.name && this.fetchedNames[file.id] === undefined)
					.forEach(file => this.fetchName(file.id))
			},
		},
	},

	methods: {
		previewUrl(fileId) {
			return generateUrl('core/preview?fileId={fileId}&x=64&y=64&mimeFallback=true&a=0', { fileId })
		},
		fileName(file) {
			return file.name || this.fetchedNames[file.id] || ''
		},
		fetchName(fileId) {
			this.fetchedNames[fileId] = null
			axios.get(generateOcsUrl('apps/assistant/api/v1/file/{fileId}/info', { fileId }))
				.then((response) => {
					this.fetchedNames[fileId] = response.data.ocs.data?.name ?? null
				})
				.catch((error) => {
					console.error('Could not get the name of the attached file', error)
				})
		},
	},
}
</script>

<style lang="scss" scoped>
.document-previews {
	display: flex;
	flex-direction: row;
	flex-wrap: wrap;
	gap: var(--default-grid-baseline);
	margin: 0;
	padding: 0;
	list-style: none;

	&__item {
		display: flex;
		align-items: center;
		gap: calc(2 * var(--default-grid-baseline));
		max-width: 260px;
		padding: var(--default-grid-baseline);
		padding-inline-end: calc(var(--default-grid-baseline) / 2);
		box-sizing: border-box;
		border: 1px solid var(--color-border);
		border-radius: var(--border-radius-container);
		background-color: var(--color-main-background);

		&--uploading {
			padding-inline-end: calc(2 * var(--default-grid-baseline));
			color: var(--color-text-maxcontrast);
		}
	}

	&__thumbnail {
		display: flex;
		align-items: center;
		justify-content: center;
		flex-shrink: 0;
		width: 40px;
		height: 40px;
		box-sizing: border-box;
		object-fit: cover;
		border: 1px solid var(--color-border);
		border-radius: var(--border-radius-element);
		background-color: var(--color-background-dark);
	}

	&__name {
		min-width: 0;
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
	}

	&__delete {
		flex-shrink: 0;
	}
}
</style>
