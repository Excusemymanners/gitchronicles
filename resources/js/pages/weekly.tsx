import { Head, Link } from '@inertiajs/react';
import LanguageBar from '@/components/home/language-bar';
import { Chapters, Fact } from '@/components/home/repository-card';
import { useI18n } from '@/hooks/use-i18n';
import AppLayout, { pageContainer } from '@/layouts/app-layout';
import { formatDay, formatNumber } from '@/lib/format';
import type { WeeklyEntry } from '@/types/weekly';

type Props = {
    /** Lunea săptămânii arătate (YYYY-MM-DD); `null` cât timp nu s-a ales niciun top. */
    week: string | null;
    /** Toate săptămânile alese, cea mai nouă prima. */
    weeks: string[];
    entries: WeeklyEntry[];
};

const focusRing = 'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent';

/**
 * „Top săptămânal”: cele 10 repository-uri care au câștigat cele mai multe stele în săptămâna aleasă (comanda
 * `weekly:pick`, în fiecare luni). Primele trei sunt evidențiate; fiecare loc arată analiza GitChronicle când e gata,
 * altfel cât a înaintat documentarea lui.
 */
export default function Weekly({ week, weeks, entries }: Props) {
    const { t } = useI18n();
    const podium = entries.slice(0, 3);
    const rest = entries.slice(3);
    const earlier = weeks.filter((other) => other !== week);

    return (
        <AppLayout>
            <Head title={t('weekly.title')} />

            <div className={`py-10 sm:py-14 ${pageContainer}`}>
                <header>
                    <h1 className="text-2xl font-semibold tracking-tight sm:text-3xl">{t('weekly.title')}</h1>
                    <p className="mt-2 max-w-2xl text-ink-muted">{t('weekly.lead')}</p>
                    {week && (
                        <p className="mt-4 text-sm font-medium text-accent">
                            <time dateTime={week}>{t('weekly.weekOf', { day: formatDay(week) })}</time>
                        </p>
                    )}
                </header>

                {entries.length === 0 ? (
                    <p className="mt-8 rounded-lg border border-dashed border-line-strong px-6 py-10 text-center text-sm text-ink-muted">
                        {t('weekly.empty')}{' '}
                        <Link href="/discover" className={`rounded-sm font-medium text-accent hover:underline ${focusRing}`}>
                            {t('nav.discover')}
                        </Link>
                    </p>
                ) : (
                    <>
                        <ol className="mt-8 grid gap-4 lg:grid-cols-3">
                            {podium.map((entry) => (
                                <Place key={entry.position} entry={entry} featured />
                            ))}
                        </ol>

                        {rest.length > 0 && (
                            <ol start={4} className="mt-4 grid gap-4 sm:grid-cols-2">
                                {rest.map((entry) => (
                                    <Place key={entry.position} entry={entry} />
                                ))}
                            </ol>
                        )}
                    </>
                )}

                {earlier.length > 0 && (
                    <nav aria-labelledby="weekly-archive" className="mt-12 border-t border-line pt-6">
                        <h2 id="weekly-archive" className="text-sm font-semibold text-ink-muted">
                            {t('weekly.archive')}
                        </h2>
                        <ul className="mt-3 flex flex-wrap gap-2">
                            {earlier.map((other) => (
                                <li key={other}>
                                    <Link
                                        href={`/weekly?week=${other}`}
                                        className={`inline-flex rounded-md bg-surface px-3 py-1.5 text-sm text-ink-muted shadow-xs ring-1 ring-line ring-inset hover:bg-surface-2 hover:text-ink ${focusRing}`}
                                    >
                                        {formatDay(other)}
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    </nav>
                )}
            </div>
        </AppLayout>
    );
}

/** Un loc din top: numărul locului, numele, cifrele săptămânii și analiza (sau cât a înaintat ea). */
function Place({ entry, featured = false }: { entry: WeeklyEntry; featured?: boolean }) {
    const { t, plural } = useI18n();
    const repository = entry.repository;
    const isReady = repository !== null && (repository.status === 'ready' || repository.status === 'updating');
    const [owner, name] = entry.full_name.split('/');
    const description = repository?.description ?? entry.description;

    return (
        <li
            className={`relative flex flex-col rounded-lg border bg-surface p-5 shadow-card sm:p-6 ${
                featured ? 'border-accent/40 ring-1 ring-accent/15' : 'border-line'
            }`}
        >
            <div className="flex items-start gap-4">
                <span
                    aria-hidden="true"
                    className={`shrink-0 font-display leading-none font-semibold tabular-nums ${featured ? 'text-4xl text-accent' : 'text-2xl text-ink-subtle'}`}
                >
                    {entry.position}
                </span>
                <div className="min-w-0 flex-1">
                    <h2>
                        <span className="sr-only">
                            {t('weekly.rank')} {entry.position}:{' '}
                        </span>
                        <span className="block truncate text-small text-ink-subtle">{owner}</span>
                        {repository ? (
                            <Link
                                href={repository.path}
                                className={`block rounded-sm font-display font-semibold tracking-tight break-words text-ink hover:text-accent ${featured ? 'text-2xl' : 'text-xl'} ${focusRing}`}
                            >
                                {name}
                            </Link>
                        ) : (
                            <span
                                className={`block font-display font-semibold tracking-tight break-words text-ink ${featured ? 'text-2xl' : 'text-xl'}`}
                            >
                                {name}
                            </span>
                        )}
                    </h2>
                    <p className="mt-1 flex flex-wrap gap-x-4 gap-y-1 text-sm">
                        {entry.growth !== null && (
                            <span className="font-semibold text-accent tabular-nums">
                                {t('weekly.growth', {
                                    value: formatNumber(entry.growth),
                                })}
                            </span>
                        )}
                        <span className="text-ink-muted tabular-nums">
                            ★{' '}
                            {t('weekly.stars', {
                                value: formatNumber(entry.stars),
                            })}
                        </span>
                        {entry.language && <span className="text-ink-muted">{entry.language}</span>}
                    </p>
                </div>
            </div>

            {description && <p className={`mt-3 text-sm leading-6 text-ink-muted ${featured ? 'line-clamp-4' : 'line-clamp-2'}`}>{description}</p>}

            {isReady && repository ? (
                <div className="mt-auto pt-5">
                    {repository.facts.languages.length > 0 && <LanguageBar languages={repository.facts.languages} />}
                    <ul className="mt-4 flex flex-wrap gap-x-5 gap-y-1 text-[0.8125rem] text-ink-muted">
                        <Fact label={plural('files', repository.facts.file_count)} />
                        <Fact label={plural('modules', repository.facts.module_count)} />
                        {repository.facts.commit_count > 0 && <Fact label={plural('commits', repository.facts.commit_count)} />}
                    </ul>
                    <div className="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-line pt-4">
                        <Chapters repositoryPath={repository.path} facts={repository.facts} />
                        <Link
                            href={repository.path}
                            className={`inline-flex items-center rounded-md bg-accent-strong px-3 py-1.5 text-sm font-semibold text-on-accent shadow-xs hover:bg-accent-strong-hover ${focusRing}`}
                        >
                            {t('weekly.open')}
                        </Link>
                    </div>
                </div>
            ) : (
                <div className="mt-auto flex flex-wrap items-center justify-between gap-3 pt-5">
                    <State entry={entry} />
                    <a
                        href={entry.github_url}
                        target="_blank"
                        rel="noopener noreferrer"
                        className={`rounded-sm text-sm font-medium text-ink-muted hover:text-accent ${focusRing}`}
                    >
                        {t('weekly.github')} <span aria-hidden="true">↗︎</span>
                        <span className="sr-only"> {t('common.opensInNewTab')}</span>
                    </a>
                </div>
            )}
        </li>
    );
}

/** Cât a înaintat documentarea unui loc care nu e încă publicat. */
function State({ entry }: { entry: WeeklyEntry }) {
    const { t } = useI18n();
    const state = entry.request_state;
    const failed = state === 'failed' || state === 'rejected';
    const key = failed ? 'failed' : state === 'claimed' || state === 'processing' || entry.repository ? 'processing' : 'waiting';

    return (
        <p
            className={`inline-flex items-center gap-2 rounded-full px-2.5 py-1 text-xs font-medium ${
                failed ? 'bg-danger-soft text-danger-ink' : 'bg-info-soft text-info-ink'
            }`}
        >
            {!failed && <span aria-hidden="true" className="size-1.5 animate-pulse rounded-full bg-current" />}
            {t(`weekly.states.${key}`)}
        </p>
    );
}
