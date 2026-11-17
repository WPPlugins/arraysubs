/**
 * Block-editor surface for the per-post access restriction.
 *
 * Adds an "Access Restriction" panel to the document (right) sidebar. The
 * configuration travels as a top-level REST field on the post entity rather
 * than post meta, because meta is only exposed in the posts REST schema for
 * post types that support `custom-fields`.
 */
import { registerPlugin } from '@wordpress/plugins';
import { PluginDocumentSettingPanel } from '@wordpress/editor';
import { useSelect } from '@wordpress/data';
import { useEntityProp } from '@wordpress/core-data';
import { store as editorStore } from '@wordpress/editor';
import { __ } from '@wordpress/i18n';

import RestrictionPanel from './RestrictionPanel';
import './style.scss';

const REST_FIELD =
	( window.ArraySubsPostRestriction &&
		window.ArraySubsPostRestriction.restField ) ||
	'arraysubs_restriction';

const AccessRestrictionPanel = () => {
	const postType = useSelect(
		( select ) => select( editorStore ).getCurrentPostType(),
		[]
	);

	const [ value, setValue ] = useEntityProp(
		'postType',
		postType,
		REST_FIELD
	);

	if ( ! postType ) {
		return null;
	}

	return (
		<PluginDocumentSettingPanel
			name="arraysubs-access-restriction"
			title={ __( 'Access Restriction', 'arraysubs' ) }
			className="arraysubs-access-restriction-panel"
		>
			<RestrictionPanel
				value={ value }
				onChange={ ( config ) => setValue( JSON.stringify( config ) ) }
			/>
		</PluginDocumentSettingPanel>
	);
};

registerPlugin( 'arraysubs-access-restriction', {
	render: AccessRestrictionPanel,
} );
