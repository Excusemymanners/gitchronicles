import { useMemo, useState } from 'react';
import MermaidDiagram from '@/components/diagrams/mermaid-diagram';
import { CodeLink, StepList } from '@/components/diagrams/step-list';
import type { Diagram, DiagramClass, DiagramSet, MissingReason } from '@/components/diagrams/types';
import { useI18n } from '@/hooks/use-i18n';
import type { TranslationKey } from '@/lang';

const focusRing = 'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent';

/** At most this many methods are listed under a class (the box itself shows four). */
const LISTED_METHODS = 8;

/**
 * The "Classes" section: one card per class diagram (the core classes first, then one per module or family),
 * or the one sentence that says why there is none.
 */
export function ClassViews({ diagrams, missing }: { diagrams: Diagram[]; missing: DiagramSet['missing'] }) {
    if (diagrams.length === 0) {
        return <MissingView view="classes" reason={missing.classes} languages={missing.languages} />;
    }

    return (
        <div className="flex flex-col gap-6">
            {diagrams.map((diagram) => (
                <ClassCard key={diagram.key} diagram={diagram} />
            ))}
        </div>
    );
}

/** The "Usage" section: who uses the project, what they can do and the code that answers, or why it is missing. */
export function UsageView({ diagram, missing }: { diagram: Diagram | null; missing: DiagramSet['missing'] }) {
    const { t } = useI18n();
    const [activeStep, setActiveStep] = useState<number | null>(null);
    const step = activeStep === null || !diagram ? null : diagram.steps[activeStep];
    const highlight = useMemo(() => (step ? { edges: [[step.from, step.to] as [string, string]], nodes: [step.from, step.to] } : undefined), [step]);

    if (!diagram) {
        return <MissingView view="usage" reason={missing.usage} languages={missing.languages} />;
    }

    return (
        <article className="rounded-lg border border-line bg-surface p-4 shadow-card sm:p-6">
            <ViewHeading diagram={diagram} />
            <div className="mt-4 flex flex-col gap-4">
                <MermaidDiagram code={diagram.mermaid} title={diagram.title} highlight={highlight} fitWidth />
                <StepList title={t('diagrams.views.actions')} steps={diagram.steps} shown={diagram.steps} activeNode={null} activeStep={activeStep} onActive={setActiveStep} columns />
                <p className="text-xs text-ink-subtle">{t('diagrams.views.fromCode')}</p>
            </div>
        </article>
    );
}

/** One class diagram with the question it answers, how to read it, its classes and the evidence of its arrows. */
function ClassCard({ diagram }: { diagram: Diagram }) {
    const { t } = useI18n();
    const [activeStep, setActiveStep] = useState<number | null>(null);
    const [activeClass, setActiveClass] = useState<string | null>(null);
    const step = activeStep === null ? null : diagram.steps[activeStep];
    const highlight = useMemo(
        () => (step ? { edges: [[step.from, step.to] as [string, string]], nodes: [step.from, step.to] } : activeClass ? { nodes: [activeClass] } : undefined),
        [step, activeClass],
    );

    return (
        <article className="rounded-lg border border-line bg-surface p-4 shadow-card sm:p-6">
            <ViewHeading diagram={diagram} />
            <div className="mt-4 flex flex-col gap-4">
                <MermaidDiagram code={diagram.mermaid} title={diagram.title} highlight={highlight} fitWidth />
                <ClassList classes={diagram.classes} activeClass={activeClass} onActive={setActiveClass} />
                <StepList title={t('diagrams.views.relations')} steps={diagram.steps} shown={diagram.steps} activeNode={activeClass} activeStep={activeStep} onActive={setActiveStep} columns />
                <p className="text-xs text-ink-subtle">{t('diagrams.views.fromCode')}</p>
            </div>
        </article>
    );
}

/** The title, the question the picture answers, its caption and the two lines on how to read it. */
function ViewHeading({ diagram }: { diagram: Diagram }) {
    const { t } = useI18n();

    return (
        <>
            <h3 className="font-display text-lg font-semibold text-ink">{diagram.title}</h3>
            {diagram.question && <p className="mt-1 max-w-[70ch] text-sm font-medium text-ink">{diagram.question}</p>}
            {diagram.caption && <p className="mt-1 max-w-[70ch] text-sm text-ink-muted">{diagram.caption}</p>}
            {diagram.reading && (
                <p className="mt-2 max-w-[80ch] text-sm leading-6 text-ink-muted">
                    <span className="font-medium text-ink">{t('diagrams.views.howToRead')}: </span>
                    {diagram.reading}
                </p>
            )}
        </>
    );
}

/** The classes of a picture: name, kind, where it is declared (linked to GitHub), how many use it, its public methods. */
function ClassList({ classes, activeClass, onActive }: { classes: DiagramClass[]; activeClass: string | null; onActive: (id: string | null) => void }) {
    const { t } = useI18n();

    if (classes.length === 0) {
        return null;
    }

    return (
        <div>
            <h4 className="text-small font-medium text-ink-subtle">{t('diagrams.views.classList')}</h4>
            <ul className="mt-2 grid gap-2 sm:grid-cols-2 xl:grid-cols-3">
                {classes.map((item) => (
                    <li
                        key={item.id}
                        tabIndex={0}
                        onPointerEnter={() => onActive(item.id)}
                        onPointerLeave={() => onActive(null)}
                        onFocus={() => onActive(item.id)}
                        onBlur={() => onActive(null)}
                        data-highlighted={activeClass === item.id ? 'true' : undefined}
                        className={`rounded-md border border-line px-3 py-2 text-sm data-[highlighted=true]:border-accent data-[highlighted=true]:bg-accent-soft ${focusRing}`}
                    >
                        <p className="flex flex-wrap items-baseline gap-x-2">
                            <code className="font-mono font-medium text-ink">{item.name}</code>
                            <span className="text-xs text-ink-subtle">{t(`diagrams.views.kinds.${item.kind}` as TranslationKey)}</span>
                            {item.used_by > 0 && <span className="text-xs text-ink-subtle">· {t('diagrams.views.usedBy', { count: item.used_by })}</span>}
                        </p>
                        <p className="mt-0.5 text-xs text-ink-subtle">
                            <CodeLink code={{ path: item.path, line: item.line, excerpt: null, url: item.url }} />
                        </p>
                        {item.methods.length > 0 && (
                            <p className="mt-1 text-xs break-words text-ink-muted">
                                {t('diagrams.views.methods', {
                                    names: item.methods.slice(0, LISTED_METHODS).join(', ') + (item.methods.length > LISTED_METHODS ? ` ${t('diagrams.content.moreItems', { count: item.methods.length - LISTED_METHODS })}` : ''),
                                })}
                            </p>
                        )}
                    </li>
                ))}
            </ul>
        </div>
    );
}

/** The sentence for each reason a view can be missing. */
const MISSING: Record<'classes' | 'usage', Partial<Record<MissingReason, TranslationKey>>> = {
    classes: {
        no_code: 'diagrams.missing.classes.no_code',
        no_classes: 'diagrams.missing.classes.no_classes',
        unconnected: 'diagrams.missing.classes.unconnected',
        not_generated: 'diagrams.missing.notGenerated',
    },
    usage: {
        no_code: 'diagrams.missing.usage.no_code',
        nothing_found: 'diagrams.missing.usage.nothing_found',
        not_generated: 'diagrams.missing.notGenerated',
    },
};

/** The one sentence shown in place of a view that does not apply to this repository. */
function MissingView({ view, reason, languages }: { view: 'classes' | 'usage'; reason: MissingReason | null; languages: string[] }) {
    const { t } = useI18n();
    const key = MISSING[view][reason ?? 'not_generated'] ?? 'diagrams.missing.notGenerated';

    return <p className="max-w-3xl rounded-lg border border-dashed border-line-strong px-4 py-3 text-sm text-ink-muted">{t(key, { languages: languages.join(', ') })}</p>;
}
