// The shape of an id the server gives a record (docs/codingStandards.md, Database and data): exactly
// ID_LENGTH letters and digits. Every browser test that checks an id in an address reads it here, and no
// other file writes the length.

/** The length of every id, in characters. */
export const ID_LENGTH = 8;

/** An id, as the source of a part of a larger pattern. */
export const ID = `[A-Za-z0-9]{${ID_LENGTH}}`;

/**
 * A pattern made of parts, an id standing where each `ID` part is: `idPattern('/checkout/', ID, '$')`.
 *
 * @param {...string} parts The pattern's source, in parts.
 * @returns {RegExp} The pattern.
 */
export function idPattern(...parts) {
    return new RegExp(parts.join(''));
}
