import { errorText } from '@/api';

/**
 * Send a request that the office presence rule may guard. `send` is called
 * with no coordinates first; only when the server answers that it needs a
 * position is the device asked for one and the request sent again. People the
 * rule does not touch, or who are on an approved network, see no prompt.
 */
export async function sendFromPlace(send) {
    try {
        return await send({});
    } catch (error) {
        if (error?.response?.status !== 422 || !error.response.data?.errors?.location) {
            throw error;
        }

        let coords;
        try {
            coords = await readLocation();
        } catch (blocked) {
            throw new Error(`${errorText(error)} ${blocked.message}`);
        }

        return send(coords);
    }
}

export async function readLocation() {
    if (!navigator.geolocation) {
        throw new Error('This browser cannot share your location.');
    }

    // High-accuracy GPS often times out indoors. Fall back to network location.
    try {
        return await probe({ enableHighAccuracy: true, timeout: 10000, maximumAge: 15000 });
    } catch (first) {
        if (first.code === 1) {
            throw first;
        }

        return probe({ enableHighAccuracy: false, timeout: 20000, maximumAge: 60000 });
    }
}

function probe(options) {
    return new Promise((resolve, reject) => {
        navigator.geolocation.getCurrentPosition(
            ({ coords }) => resolve({
                latitude: coords.latitude,
                longitude: coords.longitude,
                accuracy: coords.accuracy,
            }),
            ({ code }) => {
                let message = 'Could not read your location. Try again near a window or on office Wi‑Fi.';

                if (code === 1) {
                    message = 'Location is blocked. Allow it for SmackChat in the browser, and turn on Location Services in your device settings.';
                } else if (code === 2) {
                    message = 'Location is unavailable right now. Check that Location Services is on for your browser, then try again.';
                } else if (code === 3) {
                    message = 'Location timed out. Move closer to a window or wait a moment, then try again.';
                }

                reject(Object.assign(new Error(message), { code }));
            },
            options,
        );
    });
}

/** What the rule asks for, in the words shown to people. */
export function placeNeeds(mode) {
    return {
        location: 'your location at the office',
        network: 'the office Wi‑Fi',
        either: 'the office Wi‑Fi or your location at the office',
        both: 'the office Wi‑Fi and your location at the office',
    }[mode] || 'the office Wi‑Fi and your location at the office';
}
