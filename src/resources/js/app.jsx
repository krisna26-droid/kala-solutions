import './echo';
import React from 'react';
import { createRoot } from 'react-dom/client';
import { createInertiaApp } from '@inertiajs/react';

const pages = import.meta.glob('./Pages/**/*.jsx');

createInertiaApp({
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
