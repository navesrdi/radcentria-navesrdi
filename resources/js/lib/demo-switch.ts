import { router } from '@inertiajs/react';

/**
 * Demo role switch (P0 for judges): the session changes on the server, so any polling request of the page being
 * left (async partial reloads) must not run with the new identity — its 403 recovery would pull the new page away.
 * Cancel what is in flight and refuse new async visits until the switch has finished.
 */
export function switchDemoRole(url: string, data: Record<string, unknown>, onFinish?: () => void): void {
    router.cancelAll();
    const off = router.on('before', (event) => {
        const visit = (event as CustomEvent).detail?.visit;
        if (visit?.async) return false; // a poll of the page being left
    });
    router.post(url, data as never, {
        onFinish: () => {
            off();
            onFinish?.();
        },
    });
}
