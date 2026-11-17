/**
 * Per-post restriction configuration helpers.
 *
 * Mirrors PostRestrictionConfig on the PHP side: the same shape, the same
 * "is this actually restricting anything" test, plus the human-readable
 * summary rendered in the sidebar panel / metabox.
 */
import { __, sprintf } from '@wordpress/i18n';
import { normalizeConditionLogic } from '@/components/RestrictionRuleBuilder/conditionLogic';
import { hasAccessConditions, withRequiredLogin } from '@/components/ContentGate/accessConditions';
import { normalizeAccessRecord, isLegacyAccess, legacyAccessIsActive } from '@/components/ContentGate/restrictionCompatibility';
import legacyAccessSummary from '@/components/ContentGate/legacyAccessSummary';

const runtime = window.ArraySubsPostRestriction || {};

export const STATUS_OPTIONS = runtime.statuses || [];
export const ROLE_OPTIONS = runtime.roles || [];
export const DEFAULT_MESSAGE = runtime.defaultMessage || '';
export const CONTENT_GATE_URL = runtime.contentGateUrl || '';

export const DEFAULTS = {
	accessVersion: 2,
	enabled: false,
	status: [],
	roles: [],
	products: [],
	variations: [],
	purchased: [],
	lifetimeSpent: '',
	condition: 'and',
	feature: '',
	featureMatch: 'has',
	featureValue: '',
	featureOp: '>=',
	aggregation: 'sum',
	deniedAction: 'message',
	message: '',
	useDefaultMessage: true,
	redirectType: 'page',
	redirectPageId: 0,
	redirectPageLabel: '',
	redirectUrl: '',
	loginRequired: false,
	showToAdmins: true,
	...( runtime.defaults || {} ),
};

const asArray = ( value ) => ( Array.isArray( value ) ? value : [] );

/**
 * Normalise a stored value (JSON string or object) into a full config object.
 *
 * @param {string|Object} raw Stored configuration.
 * @return {Object} Complete configuration.
 */
export function normalize( raw ) {
	const parsed = normalizeAccessRecord( raw, 'post' );
	const config = {
		...DEFAULTS,
		...parsed,
		condition: normalizeConditionLogic( parsed.condition ),
		status: asArray( parsed.status ),
		roles: asArray( parsed.roles ),
		products: asArray( parsed.products ),
		variations: asArray( parsed.variations ),
		purchased: asArray( parsed.purchased ),
	};

	return isLegacyAccess( config ) ? config : withRequiredLogin( config );
}

/**
 * Whether the configuration expresses a real rule (matches PHP isActive()).
 *
 * @param {Object} config Configuration.
 * @return {boolean} True when the content is actually gated.
 */
export function isActive( config ) {
	if ( ! config.enabled ) {
		return false;
	}

	return isLegacyAccess( config )
		? legacyAccessIsActive( config )
		: !! config.loginRequired || hasAccessConditions( config );
}

/**
 * Map option slugs to their labels for the summary.
 *
 * @param {Array}  options Option list of { value, label }.
 * @param {Array}  values  Selected slugs.
 * @return {string} Comma separated labels.
 */
function labelsFor( options, values ) {
	return values
		.map( ( value ) => {
			const match = options.find(
				( option ) => String( option.value ) === String( value )
			);
			return match ? match.label : String( value );
		} )
		.join( ', ' );
}

/**
 * Count label for an id list ("2 products").
 *
 * @param {Array}  ids      Selected ids.
 * @param {string} singular Singular noun.
 * @param {string} plural   Plural noun.
 * @return {string} Human readable count.
 */
function countLabel( ids, singular, plural ) {
	return sprintf( '%1$d %2$s', ids.length, ids.length === 1 ? singular : plural );
}

/**
 * Build the rows shown as the "current configuration" text.
 *
 * @param {Object} config Configuration.
 * @return {Array} Rows of { label, value }.
 */
export function summarize( config ) {
	if ( ! config.enabled ) {
		return [];
	}

	if ( isLegacyAccess( config ) ) {
		return [
			{ label: __( 'Previous access', 'arraysubs' ), value: legacyAccessSummary( config ) },
			deniedRow( config ),
		];
	}

	const rows = [];
	const hasConditions = hasAccessConditions( config );

	if ( config.loginRequired || hasConditions ) {
		rows.push( {
			label: __( 'Login', 'arraysubs' ),
			value: __( 'Required', 'arraysubs' ),
		} );
	}

	if ( config.status.length ) {
		rows.push( {
			label: __( 'Subscription status', 'arraysubs' ),
			value: labelsFor( STATUS_OPTIONS, config.status ),
		} );
	}

	if ( config.products.length ) {
		rows.push( {
			label: __( 'Subscribed to', 'arraysubs' ),
			value: countLabel(
				config.products,
				__( 'product', 'arraysubs' ),
				__( 'products', 'arraysubs' )
			),
		} );
	}

	if ( config.variations.length ) {
		rows.push( {
			label: __( 'Subscribed to', 'arraysubs' ),
			value: countLabel(
				config.variations,
				__( 'variation', 'arraysubs' ),
				__( 'variations', 'arraysubs' )
			),
		} );
	}

	if ( config.purchased.length ) {
		rows.push( {
			label: __( 'Purchased', 'arraysubs' ),
			value: countLabel(
				config.purchased,
				__( 'product', 'arraysubs' ),
				__( 'products', 'arraysubs' )
			),
		} );
	}

	if ( config.roles.length ) {
		rows.push( {
			label: __( 'User roles', 'arraysubs' ),
			value: labelsFor( ROLE_OPTIONS, config.roles ),
		} );
	}

	if ( String( config.lifetimeSpent ?? '' ).trim() !== '' ) {
		rows.push( {
			label: __( 'Lifetime spend', 'arraysubs' ),
			value: sprintf(
				/* translators: %s: minimum amount */
				__( 'at least %s', 'arraysubs' ),
				String( config.lifetimeSpent )
			),
		} );
	}

	if ( String( config.feature ?? '' ).trim() !== '' ) {
		rows.push( {
			label: __( 'Plan feature', 'arraysubs' ),
			value: featureSummary( config ),
		} );
	}

	if ( rows.length > 2 ) {
		rows.unshift( {
			label: __( 'Match', 'arraysubs' ),
			value:
				normalizeConditionLogic( config.condition ) === 'or'
					? __( 'ANY of the rules', 'arraysubs' )
					: __( 'ALL of the rules', 'arraysubs' ),
		} );
	}

	if ( ! rows.length ) {
		return [];
	}

	rows.push( deniedRow( config ) );

	return rows;
}

/**
 * Summarise the plan-feature rule.
 *
 * @param {Object} config Configuration.
 * @return {string} Human readable rule.
 */
function featureSummary( config ) {
	const amount = String( config.featureValue ) !== '' ? config.featureValue : '1';

	switch ( config.featureMatch ) {
		case 'min_total':
			return sprintf(
				/* translators: 1: feature name, 2: amount */
				__( '%1$s — combined at least %2$s', 'arraysubs' ),
				config.feature,
				amount
			);
		case 'min_single':
			return sprintf(
				/* translators: 1: feature name, 2: amount */
				__( '%1$s — one plan at least %2$s', 'arraysubs' ),
				config.feature,
				amount
			);
		case 'custom':
			return sprintf(
				/* translators: 1: feature name, 2: operator, 3: amount */
				__( '%1$s %2$s %3$s', 'arraysubs' ),
				config.feature,
				config.featureOp,
				amount
			);
		case 'has':
		default:
			return sprintf(
				/* translators: %s: feature name */
				__( '%s — has the feature', 'arraysubs' ),
				config.feature
			);
	}
}

/**
 * Summarise what happens when access is denied.
 *
 * @param {Object} config Configuration.
 * @return {Object} Row of { label, value }.
 */
function deniedRow( config ) {
	if ( config.deniedAction === 'redirect' ) {
		const target =
			config.redirectType === 'page'
				? config.redirectPageId
					? config.redirectPageLabel ||
					  sprintf(
							/* translators: %d: page ID */
							__( 'page #%d', 'arraysubs' ),
							config.redirectPageId
					  )
					: __( 'no page selected', 'arraysubs' )
				: config.redirectUrl || __( 'no URL set', 'arraysubs' );

		return {
			label: __( 'If denied', 'arraysubs' ),
			value: sprintf(
				/* translators: %s: redirect destination */
				__( 'Redirect to %s', 'arraysubs' ),
				target
			),
		};
	}

	return {
		label: __( 'If denied', 'arraysubs' ),
		value: config.useDefaultMessage === false && String( config.message || '' ).replace( /<[^>]*>/g, '' ).replace( /&nbsp;|&#160;|&#xA0;/gi, ' ' ).trim()
			? __( 'Show custom message', 'arraysubs' )
			: __( 'Show default message', 'arraysubs' ),
	};
}

/**
 * Warning shown when the restriction is switched on but gates nothing.
 *
 * @param {Object} config Configuration.
 * @return {string} Warning text, or an empty string.
 */
export function warningFor( config ) {
	if ( config.enabled && ! isActive( config ) ) {
		return __(
			'The restriction is switched on but no rule is selected, so this content stays public.',
			'arraysubs'
		);
	}

	if (
		isActive( config ) &&
		config.deniedAction === 'redirect' &&
		( ( config.redirectType === 'page' && ! config.redirectPageId ) ||
			( config.redirectType === 'url' && ! config.redirectUrl ) )
	) {
		return __(
			'No redirect destination is set, so denied visitors will see the restricted message instead.',
			'arraysubs'
		);
	}

	return '';
}
