/**
 * ArraySubs — "Restricted Content" block registration.
 *
 * A dynamic InnerBlocks container that gates its nested blocks on the frontend
 * (render.php) by reusing the [arraysubs_restrict] / [arraysubs_visibility]
 * shortcodes.
 */
import { registerBlockType } from '@wordpress/blocks';
import { addFilter } from '@wordpress/hooks';
import { normalizeAccessRecord } from '@/components/ContentGate/restrictionCompatibility';

import metadata from './block.json';
import Edit from './edit';
import save from './save';
import './editor.scss';

// The parser supplies the raw saved comment attributes before schema defaults.
// Newly inserted blocks do not pass through this filter; Edit stamps version 2.
addFilter(
	'blocks.getBlockAttributes',
	'arraysubs/content-restricted-compatibility',
	( attributes, blockType, innerHTML, rawAttributes ) =>
		blockType.name === metadata.name
			? { ...attributes, ...normalizeAccessRecord( rawAttributes, 'gutenberg' ) }
			: attributes
);

registerBlockType( metadata, {
	edit: Edit,
	save,
} );
