/**
 * Classic-editor surface for the per-post access restriction.
 *
 * Mounts the same summary + modal into the side metabox rendered below the
 * Publish box, and keeps the hidden input in sync so the configuration is
 * submitted with the post form (no separate save step).
 */
import { createRoot, useState } from '@wordpress/element';

import RestrictionPanel from './RestrictionPanel';
import { normalize } from './config';
import './style.scss';

const FIELD_ID =
	( window.ArraySubsPostRestriction &&
		window.ArraySubsPostRestriction.formField ) ||
	'arraysubs_post_restriction_config';

const MetaBoxApp = ( { input } ) => {
	const [ value, setValue ] = useState( () =>
		JSON.stringify( normalize( input.value ) )
	);

	return (
		<RestrictionPanel
			value={ value }
			onChange={ ( config ) => {
				const next = JSON.stringify( config );
				input.value = next;
				setValue( next );
			} }
		/>
	);
};

function mount() {
	const container = document.querySelector( '[data-arraysubs-post-restriction]' );
	const input = document.getElementById( FIELD_ID );

	if ( ! container || ! input || container.dataset.arraysubsMounted ) {
		return;
	}

	container.dataset.arraysubsMounted = '1';
	createRoot( container ).render( <MetaBoxApp input={ input } /> );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', mount );
} else {
	mount();
}
