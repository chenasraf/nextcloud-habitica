/**
 * Options for t() and n() when the result is rendered as text, e.g. with {{ }}: Vue escapes it
 * already, and escaping the inserted values in t() as well shows them as HTML entities.
 */
export const PLAIN = { escape: false } as const
