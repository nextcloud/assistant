<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="source-cards">
		<h4 :id="headingId" class="source-cards__heading">
			{{ t('assistant', 'Sources') }}
		</h4>
		<ul class="source-cards__list" :aria-labelledby="headingId">
			<!-- the URL is not unique: all messages of a Talk conversation have the same one -->
			<li v-for="(card, index) in cards" :key="index">
				<a class="source-cards__card"
					:href="card.url"
					:title="card.title"
					target="_blank"
					rel="noopener noreferrer"
					@click="onClick($event, card)">
					<img v-if="card.thumbnail"
						class="source-cards__thumbnail"
						:class="{ 'source-cards__thumbnail--preview': card.isPreview }"
						:src="card.thumbnail"
						alt=""
						loading="lazy"
						@error="failedThumbnails.push(card.thumbnail)">
					<NcIconSvgWrapper v-else
						class="source-cards__thumbnail source-cards__thumbnail--icon"
						:svg="linkSvg"
						:size="24" />
					<span class="source-cards__text">
						<span class="source-cards__name">{{ card.name }}</span>
						<span v-if="card.detail" class="source-cards__detail">{{ card.detail }}</span>
					</span>
				</a>
			</li>
		</ul>
	</div>
</template>

<script>
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'

import LinkSvg from '@material-symbols/svg-700/outlined/link.svg?raw'

import { generateUrl } from '@nextcloud/router'
import { getItemName } from './sourceLinks.js'

let instanceCount = 0

export default {
	name: 'SourceCards',

	components: {
		NcIconSvgWrapper,
	},

	props: {
		// resolved references (as returned by the references/resolve OCS API) of the Nextcloud items an answer links to
		references: {
			type: Array,
			required: true,
		},
	},

	data() {
		return {
			headingId: `source-cards-${++instanceCount}`,
			linkSvg: LinkSvg,
			// URLs of the images that could not be loaded
			failedThumbnails: [],
		}
	},

	computed: {
		cards() {
			return this.references.map((reference) => {
				const og = reference.openGraphObject
				if (reference.richObjectType === 'file' && reference.richObject) {
					const file = reference.richObject
					const folder = file.path.substring(0, file.path.lastIndexOf('/')) || '/'
					// a thumbnail for pictures and videos, the icon of the file type for documents
					const previewUrl = file['preview-available'] && /^(image|video)\//.test(file.mimetype)
						? generateUrl('/core/preview?fileId={fileId}&x=96&y=96&a=0', { fileId: file.id })
						: null
					const thumbnail = this.getFirstWorkingImage(previewUrl, window.OC?.MimeType?.getIconUrl(file.mimetype))
					return {
						url: og.link ?? file.link,
						name: file.name,
						detail: folder,
						title: file.path,
						thumbnail,
						isPreview: thumbnail !== null && thumbnail === previewUrl,
						file,
					}
				}
				const name = getItemName(reference)
				// Deck does not set a description for its cards, show the board instead
				const boardTitle = reference.richObjectType === 'deck-card' ? reference.richObject?.board?.title : null
				return {
					url: og.link ?? og.id,
					name,
					detail: og.description ?? boardTitle,
					title: name,
					thumbnail: this.getFirstWorkingImage(og.thumb),
					isPreview: false,
					file: null,
				}
			})
		},
	},

	methods: {
		/**
		 * @param {...(string|null|undefined)} urls Image URLs, the preferred one first
		 * @return {string|null} null if there is none, the link icon is shown then
		 */
		getFirstWorkingImage(...urls) {
			return urls.find((url) => url && !this.failedThumbnails.includes(url)) ?? null
		},
		onClick(event, card) {
			// let the browser handle clicks that open the link in a new tab or window, or download it
			if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
				return
			}
			// open files in the Viewer when it can show them, everything else in a new tab
			if (card.file && OCA?.Viewer?.mimetypes?.includes(card.file.mimetype)) {
				event.preventDefault()
				OCA.Viewer.open({ path: card.file.path })
			}
		},
	},
}
</script>

<style lang="scss" scoped>
.source-cards {
	margin-top: calc(var(--default-grid-baseline) * 3);

	&__heading {
		margin: 0 0 calc(var(--default-grid-baseline) * 2) 0;
		font-size: var(--font-size-small);
		font-weight: normal;
		color: var(--color-text-maxcontrast);
	}

	&__list {
		display: grid;
		grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
		gap: calc(var(--default-grid-baseline) * 2);
	}

	&__card {
		display: flex;
		align-items: center;
		gap: calc(var(--default-grid-baseline) * 3);
		height: 100%;
		padding: calc(var(--default-grid-baseline) * 2);
		border: 1px solid var(--color-border);
		border-radius: var(--border-radius-container);
		background-color: var(--color-main-background);
		color: var(--color-main-text);
		text-decoration: none;
		transition: background-color var(--animation-quick);

		&:hover {
			background-color: var(--color-background-hover);
		}

		&:focus-visible {
			outline: 2px solid var(--color-main-text);
			box-shadow: 0 0 0 4px var(--color-main-background);
		}

		@media (prefers-reduced-motion: reduce) {
			transition: none;
		}
	}

	&__thumbnail {
		flex-shrink: 0;
		width: 40px;
		height: 40px;
		border-radius: var(--border-radius-element);
		object-fit: contain;

		&--preview {
			object-fit: cover;
		}

		&--icon {
			color: var(--color-text-maxcontrast);
		}
	}

	&__text {
		display: flex;
		flex-direction: column;
		min-width: 0;
	}

	&__name,
	&__detail {
		overflow: hidden;
		white-space: nowrap;
		text-overflow: ellipsis;
	}

	&__name {
		font-weight: bold;
	}

	&__detail {
		color: var(--color-text-maxcontrast);
		font-size: var(--font-size-small);
	}
}
</style>
