/**
 * Links that connect the phone app to this server. The app is the same for every
 * company, so it has to be told the address once.
 *
 * A QR code holds a plain web address, so any camera makes sense of it. The app reads
 * the server out of it, and the invite too when there is one. Neither is a sign-in.
 */
const SCHEME = 'smackchat://';

/** What the company's QR code says. It has no secret, so one code does for everybody. */
export function companyAddress(origin) {
    return `${origin}/login`;
}

/** Opens the app on this phone, on the page that connects it to this server. */
export function openAppLink(origin) {
    return `${SCHEME}connect?server=${encodeURIComponent(origin)}`;
}

/** Opens an invite in the app on this phone. */
export function openInviteLink(origin, token) {
    return `${SCHEME}invite/${encodeURIComponent(token)}?server=${encodeURIComponent(origin)}`;
}

/** Android, iPhone and iPad. An iPad says it is a Mac, but no Mac has a touch screen. */
export function isPhone({ userAgent = '', platform = '', maxTouchPoints = 0 } = {}) {
    return /Android|iPhone|iPad|iPod/i.test(userAgent) || (platform === 'MacIntel' && maxTouchPoints > 1);
}
