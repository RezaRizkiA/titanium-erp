import type { Page } from '@inertiajs/core';
import { ref } from 'vue';

function generateUuidV4(): string {
    if (typeof globalThis.crypto?.randomUUID === 'function') {
        return globalThis.crypto.randomUUID();
    }

    const bytes = new Uint8Array(16);

    if (typeof globalThis.crypto?.getRandomValues === 'function') {
        globalThis.crypto.getRandomValues(bytes);
    } else {
        throw new Error('Secure random number generation is unavailable in this browser.');
    }

    // RFC 4122 version 4 and variant bits
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;

    const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');

    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

export function hasFlashError(page: Page): boolean {
    const flash = page.props.flash;

    if (typeof flash !== 'object' || flash === null || !('error' in flash)) {
        return false;
    }

    return Boolean(flash.error);
}

export function useIdempotencyKey() {
    const key = ref<string>(generateUuidV4());

    const rotate = (): string => {
        key.value = generateUuidV4();

        return key.value;
    };

    const headers = (): Record<string, string> => ({
        'Idempotency-Key': key.value,
    });

    return {
        key,
        headers,
        rotate,
    };
}
