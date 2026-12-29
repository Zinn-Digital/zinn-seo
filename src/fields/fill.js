/**
 * Click a suggested title or description to edit it (zs-757): an empty field whose placeholder
 * is the generated text gets that text as its value when it is focused, marked, so typing replaces
 * it. Left unchanged, it is emptied again on the way out, so the page keeps following its template.
 * Pure, shared by the classic, term and profile screens and the block editor panel.
 */

/**
 * The value a field takes when it is focused.
 *
 * @param {string}  value       What the field holds.
 * @param {string}  placeholder The suggested text.
 * @param {boolean} on          Whether click-to-edit is switched on.
 * @return {string|null} The text to put in, or null to leave the field alone.
 */
export function fillOnFocus( value, placeholder, on ) {
	if ( ! on || ( value || '' ) !== '' ) {
		return null;
	}
	const text = ( placeholder || '' ).trim();
	return text ? text : null;
}

/**
 * The value a field takes when it loses focus.
 *
 * @param {string}      value  What the field holds now.
 * @param {string|null} filled The text put in on focus (null when nothing was).
 * @return {string|null} '' to empty it again (unchanged suggestion), or null to keep it.
 */
export function revertOnBlur( value, filled ) {
	return filled !== null && filled !== undefined && value === filled
		? ''
		: null;
}

/**
 * Mark the text that was just put in, so typing replaces it (like a browser's address bar) and
 * an arrow key or a second click keeps it for editing. The click that focused the field sets the
 * cursor after the focus event and would lose the marking, so it is marked again on that click;
 * a range the person dragged is left alone.
 *
 * @param {HTMLInputElement|HTMLTextAreaElement} field The field that was filled on focus.
 * @param {string}                               text  The text put in.
 */
export function selectFilled( field, text ) {
	let marked = false;
	const mark = () => {
		marked = true;
		if (
			field.ownerDocument.activeElement === field &&
			field.value === text &&
			field.selectionStart === field.selectionEnd
		) {
			field.select();
		}
	};
	const timer = setTimeout( mark );
	const events = [ 'click', 'keydown', 'blur' ];
	const done = ( event ) => {
		const waiting = ! marked;
		clearTimeout( timer );
		events.forEach( ( name ) => field.removeEventListener( name, done ) );
		if (
			'click' === event.type ||
			( 'keydown' === event.type && waiting )
		) {
			mark();
		}
	};
	events.forEach( ( name ) => field.addEventListener( name, done ) );
}
