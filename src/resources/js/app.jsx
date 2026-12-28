import React from 'react';
import { createRoot } from 'react-dom/client';
import { createInertiaApp } from '@inertiajs/react';
// The product typeface, bundled with the app (no request to a font service).
import '@fontsource-variable/plus-jakarta-sans';

const pages = import.meta.glob('./Pages/**/*.jsx');

createInertiaApp({
    // A thin bar in the brand's terracotta while a request runs; staff pages add skeletons.
    progress: { color: '#C8856E', delay: 200, showSpinner: false },
    resolve: async (name) => {
        const loader = pages[`./Pages/${name}.jsx`];
        if (!loader) {
            throw new Error(`Inertia page [${name}] not found.`);
        }
        return await loader();
    },
    setup({ el, App, props }) {
        createRoot(el).render(<App {...props} />);
    },
});
