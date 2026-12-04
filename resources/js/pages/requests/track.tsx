import { Head, Link } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { useI18n } from '@/hooks/use-i18n';
import AppLayout, { pageContainer } from '@/layouts/app-layout';
import { staticSite } from '@/lib/static-site';

/** The states a request goes through (labels of its Issue, see deploy/vercel/lib/requests.js). */
type RequestState = 'received' | 'claimed' | 'processing' | 'published' | 'failed';

type Status =
    | { kind: 'loading' }
    | { kind: 'not_found' }
    | { kind: 'unavailable' }
    | { kind: 'found'; state: RequestState; fullName: string; link: string | null };

const OPEN_STATES: RequestState[] = ['received', 'claimed', 'processing'];

const POLL_MS = 15000;

const focusRing = 'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent';

/**
 * The status page of a request on the static site (/request/?id=…&token=…, the link the form showed). There is no
 * server to render it: the page asks the status function itself, and again every 15 seconds while the request is
 * open. It shows only the state, the repository and, once published, the link to its pages; never an email.
 */
export default function RequestTrack() {
    const { t } = useI18n();
    const [status, setStatus] = useState<Status>({ kind: 'loading' });

    useEffect(() => {
        const query = new URLSearchParams(window.location.search);
        const address = `${staticSite()?.statusApi ?? '/api/status'}?${new URLSearchParams({ id: query.get('id') ?? '', token: query.get('token') ?? '' })}`;
        let timer: number | undefined;
        let stopped = false;

        async function look() {
            let next: Status;

            try {
                const response = await fetch(address, { headers: { Accept: 'application/json' } });
                const answer = (await response.json()) as { ok: boolean; state?: RequestState; full_name?: string; link?: string | null };

                next =
                    response.status === 404
                        ? { kind: 'not_found' }
                        : answer.ok && answer.state
                          ? { kind: 'found', state: answer.state, fullName: answer.full_name ?? '', link: answer.link ?? null }
                          : { kind: 'unavailable' };
            } catch {
                next = { kind: 'unavailable' };
            }

            if (stopped) {
                return;
            }

            setStatus(next);

            const isOpen = next.kind === 'unavailable' || (next.kind === 'found' && OPEN_STATES.includes(next.state));

            if (isOpen) {
                timer = window.setTimeout(look, POLL_MS);
            }
        }

        void look();

        return () => {
            stopped = true;
            window.clearTimeout(timer);
        };
    }, []);

    return (
        <AppLayout>
            <Head title={t('requests.status.title')}>
                <meta head-key="robots" name="robots" content="noindex" />
            </Head>

            <section className={`mx-auto w-full max-w-2xl py-12 sm:py-16 ${pageContainer}`}>
                <p className="text-sm font-medium text-accent">{t('requests.status.title')}</p>
                {status.kind === 'found' && <h1 className="mt-3 font-display text-title font-semibold break-words text-ink">{status.fullName}</h1>}

                <div role="status" aria-live="polite" className="mt-8 rounded-xl border border-line bg-surface p-5 shadow-card">
                    {status.kind === 'found' ? (
                        <p className="text-base leading-7 text-ink-muted">{t(`requests.status.states.${status.state}`)}</p>
                    ) : (
                        <p className="text-base leading-7 text-ink-muted">
                            {status.kind === 'loading' ? t('staticSite.track.loading') : status.kind === 'not_found' ? t('staticSite.track.notFound') : t('staticSite.track.unavailable')}
                        </p>
                    )}
                </div>

                <div className="mt-8 flex flex-wrap items-center gap-x-5 gap-y-3 text-sm font-medium">
                    {status.kind === 'found' && status.link !== null && (
                        <Link href={status.link} className={`rounded-md text-accent hover:underline ${focusRing}`}>
                            {t('requests.status.open')}
                        </Link>
                    )}
                    <Link href="/" className={`rounded-md text-ink-muted hover:text-ink ${focusRing}`}>
                        {t('requests.status.home')}
                    </Link>
                </div>

                <p className="mt-8 text-small text-ink-subtle">{t('staticSite.track.keepLink')}</p>
            </section>
        </AppLayout>
    );
}
