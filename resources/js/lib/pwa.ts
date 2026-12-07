export function registerServiceWorker(): void {
    if (
        typeof window === 'undefined' ||
        !('serviceWorker' in navigator) ||
        import.meta.env.DEV
    ) {
        return;
    }

    const register = () => {
        void navigator.serviceWorker
            .register('/sw.js', { scope: '/' })
            .catch(() => {
                // Service worker registration is progressive; failures never block core app usage.
            });
    };

    if (document.readyState === 'complete') {
        register();
        return;
    }

    window.addEventListener('load', register, { once: true });
}
