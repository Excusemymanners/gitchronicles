import type { Page } from '@inertiajs/core';
import { router } from '@inertiajs/react';

/*
 * The static copy of GitChronicle (on Vercel, written by `php artisan static:export`). Its pages are plain HTML files
 * with the full Inertia page object inside, and there is no Laravel server behind them. The exported HTML sets
 * window.__GITCHRONICLE_STATIC__; when it is there:
 *
 * - every Inertia visit becomes a full page load of the next HTML file (no request to a server), and prefetching,
 *   polling and partial reloads do nothing (the page already holds everything);
 * - the interface language is chosen in the browser (localStorage), and the props that differ in that language are
 *   merged into the page before it is drawn (the export writes them next to the English page object);
 * - the components hide what needs a server (logging in, updating, regenerating) or replace it: the request form
 *   opens a prefilled GitHub issue (or posts to the Vercel function), the assistant answers only its suggested
 *   questions (answered at export time).
 */

/** What the exported HTML says about the static site (resources/views/app.blade.php). */
export type StaticSiteConfig = {
    /** The interface languages, English first. */
    locales: string[];
    /** The Vercel function that turns the request form into a request (deploy/vercel/api/request.js). */
    requestApi: string;
    /** The Vercel function that tells the state of a request (deploy/vercel/api/status.js). */
    statusApi: string;
    /**
     * The GitHub issue form of the requests repository (STATIC_REQUESTS_VIA=issue, the default): the request form
     * opens it prefilled instead of posting to the function. Null when requests go through the function.
     */
    issueForm?: string | null;
};

declare global {
    interface Window {
        __GITCHRONICLE_STATIC__?: StaticSiteConfig;
    }
}

/** The localStorage key of the interface language chosen on the static site (read again in app.blade.php). */
const LOCALE_KEY = 'gitchronicle-locale';

/** The static site's settings, or null on the live app. */
export function staticSite(): StaticSiteConfig | null {
    return typeof window === 'undefined' ? null : (window.__GITCHRONICLE_STATIC__ ?? null);
}

/** Whether this page is part of the static copy (no server behind it). */
export function isStaticSite(): boolean {
    return staticSite() !== null;
}

/**
 * The first page of a static HTML file: the English page object, with the differences of the chosen language
 * merged in (<html lang> was set from localStorage before the scripts started). Its URL is the address really
 * opened, with its query string (/request/?id=…&token=…), so Inertia does not drop it when it saves the page in the
 * history. Undefined on the live app: Inertia reads the page as usual.
 */
export function staticInitialPage(): Page | undefined {
    if (!isStaticSite()) {
        return undefined;
    }

    const page = JSON.parse(document.querySelector('script[data-page="app"]')?.textContent ?? '{}') as Page;
    const differences = JSON.parse(document.getElementById('gitchronicle-static-locales')?.textContent ?? '{}') as Record<string, Page['props']>;
    const locale = document.documentElement.lang;

    return {
        ...page,
        url: window.location.pathname + window.location.search,
        props: { ...page.props, ...(differences[locale] ?? {}) },
    };
}

/**
 * Make every Inertia visit a full page load. A plain visit (a link, router.visit) opens the next HTML file; anything
 * else (a prefetch, a poll, a partial reload, a form sent with POST or DELETE) is cancelled: there is no server to
 * answer it, and the buttons that would send one are hidden in static mode.
 */
export function installStaticNavigation(): void {
    router.on('before', (event) => {
        const { visit } = event.detail;

        event.preventDefault();

        const isPlainVisit = visit.method === 'get' && !visit.prefetch && !visit.async && visit.only.length === 0 && visit.except.length === 0;

        if (isPlainVisit) {
            window.location.assign(visit.url.href);
        }
    });
}

/** Change the interface language of the static site: remember it in the browser and load the page again. */
export function chooseStaticLocale(locale: string): void {
    try {
        localStorage.setItem(LOCALE_KEY, locale);
    } catch {
        // Private browsing without storage: the page still reloads, in the language of <html lang>.
    }

    window.location.reload();
}
