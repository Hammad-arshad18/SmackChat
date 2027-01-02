/** The version whose welcome everyone sees once. The same number as `User::WELCOME`. */
export const WELCOME = 2;

/**
 * Whether the welcome of this version opens now. Not for someone who came to answer a call: it would stand
 * between them and the person who rings. They see it the next time.
 */
export const welcomeDue = (user, query = {}) => Number.isInteger(user?.welcome_seen) && user.welcome_seen < WELCOME && !query.call;
