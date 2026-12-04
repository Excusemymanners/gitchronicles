import { ExternalLinkIcon } from '@/components/icons';
import type { DiagramStep, StepCode } from '@/components/diagrams/types';
import { useI18n } from '@/hooks/use-i18n';

const focusRing = 'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent';

export type StepListProps = {
    title: string;
    /** Every step, so an item keeps its index in the diagram's list. */
    steps: DiagramStep[];
    shown: DiagramStep[];
    activeNode: string | null;
    activeStep: number | null;
    onActive: (index: number | null) => void;
    /** Two columns on a wide screen (a list under the diagram rather than beside it). */
    columns?: boolean;
};

/** A list of steps beside a diagram: "1. Web app → Background jobs: starts processing", with the code behind it. */
export function StepList({ title, steps, shown, activeNode, activeStep, onActive, columns = false }: StepListProps) {
    const { t } = useI18n();

    return (
        <div>
            <h3 className="text-small font-medium text-ink-subtle">{title}</h3>
            <ol className={`mt-2 grid gap-1 ${columns ? 'lg:grid-flow-col lg:grid-cols-2' : ''}`} style={columns ? { gridTemplateRows: `repeat(${Math.ceil(shown.length / 2)}, auto)` } : undefined}>
                {shown.map((item) => {
                    const index = steps.indexOf(item);
                    const isLit = activeStep === index || (activeNode !== null && (item.from === activeNode || item.to === activeNode));

                    return (
                        <li
                            key={`${item.from}>${item.to}>${index}`}
                            tabIndex={0}
                            onPointerEnter={() => onActive(index)}
                            onPointerLeave={() => onActive(null)}
                            onFocus={() => onActive(index)}
                            onBlur={() => onActive(null)}
                            data-highlighted={isLit ? 'true' : undefined}
                            className={`flex gap-2.5 rounded-md px-2 py-1.5 text-sm data-[highlighted=true]:bg-accent-soft ${focusRing}`}
                        >
                            {item.step !== null ? (
                                <span className="mt-0.5 inline-flex size-5 shrink-0 items-center justify-center rounded-full bg-accent text-[0.6875rem] font-semibold text-on-accent tabular-nums">{item.step}</span>
                            ) : (
                                <span aria-hidden="true" className="mt-0.5 inline-flex size-5 shrink-0 items-center justify-center text-ink-subtle">
                                    →
                                </span>
                            )}
                            <span className="min-w-0">
                                <span className="text-ink">
                                    <span className="font-medium">{item.from_label}</span> → <span className="font-medium">{item.to_label}</span>: {item.text}
                                    {item.type === 'response' && <span className="text-ink-subtle"> ({t('diagrams.explain.answer')})</span>}
                                </span>
                                {item.code.map((code) => (
                                    <span key={`${code.path}:${code.line}`} className="mt-0.5 block text-xs text-ink-subtle">
                                        <CodeLink code={code} />
                                        {code.excerpt && <span className="block break-words">{code.excerpt}</span>}
                                    </span>
                                ))}
                            </span>
                        </li>
                    );
                })}
            </ol>
        </div>
    );
}

/** A file and line of the code, linked to GitHub when the commit is known. */
export function CodeLink({ code }: { code: StepCode }) {
    const { t } = useI18n();
    const text = (
        <span className="font-mono break-all">
            {code.path}
            {code.line !== null && `:${code.line}`}
        </span>
    );

    if (!code.url) {
        return text;
    }

    return (
        <a href={code.url} target="_blank" rel="noopener noreferrer" className={`inline-flex items-baseline gap-1 rounded-sm text-ink-muted hover:text-accent ${focusRing}`}>
            {text}
            <ExternalLinkIcon className="size-3 shrink-0 self-center" />
            <span className="sr-only"> {t('diagrams.content.onGitHub')}</span>
        </a>
    );
}
