import { Form } from "@inertiajs/react";
import { useState } from "react";
import type { FormEvent } from "react";
import PrimaryButton from "@/components/primary-button";
import TextField, { FieldError } from "@/components/text-field";
import { useI18n } from "@/hooks/use-i18n";
import { getLocale } from "@/lib/i18n";
import { isStaticSite, staticSite } from "@/lib/static-site";

type Props = {
    /** The repository link when it is already known (the front door); without it the form asks for it. */
    url?: string;
};

/**
 * The public server's "Request a repository" form: the GitHub link (unless the front door knows it), the
 * requester's email and an optional note. The "website" field is a honeypot: it is moved off screen, nobody
 * can tab to it, and only a bot fills it (the server then pretends everything worked and creates nothing).
 * The server validates and answers in the chosen language (noValidate).
 */
export default function RequestForm({ url }: Props) {
    return isStaticSite() ? <StaticRequestForm url={url} /> : <ServerRequestForm url={url} />;
}

/** The form of the live public server: an Inertia form posted to /requests. */
function ServerRequestForm({ url }: Props) {
    const { t } = useI18n();

    return (
        <Form
            action="/requests"
            method="post"
            noValidate
            className="flex flex-col gap-4 text-left"
        >
            {({ errors, processing }) => (
                <>
                    <RequestFields url={url} errors={errors} />

                    <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                        <PrimaryButton size="lg" loading={processing}>
                            {processing
                                ? t("requests.form.submitting")
                                : t("requests.form.submit")}
                        </PrimaryButton>
                    </div>
                    <p className="text-small text-ink-subtle">
                        {t("requests.form.hint")}
                    </p>
                </>
            )}
        </Form>
    );
}

type FieldErrors = Partial<Record<"url" | "email" | "note", string>>;

/** The fields shared by both forms: the link (unless known), the email, the note and the honeypot. */
function RequestFields({ url, errors }: Props & { errors: FieldErrors }) {
    const { t } = useI18n();

    return (
        <>
                {url ? (
                    <input type="hidden" name="url" value={url} />
                ) : (
                    <TextField
                        label={t("requests.form.urlLabel")}
                        name="url"
                        id="url"
                        type="url"
                        inputMode="url"
                        size="lg"
                        placeholder={t("requests.form.urlPlaceholder")}
                        autoComplete="off"
                        autoCapitalize="none"
                        spellCheck={false}
                        error={errors.url}
                    />
                )}

                <TextField
                    label={t("requests.form.emailLabel")}
                    name="email"
                    id="email"
                    type="email"
                    inputMode="email"
                    size="lg"
                    placeholder={t("requests.form.emailPlaceholder")}
                    autoComplete="email"
                    hint={t("requests.form.emailHint")}
                    error={errors.email}
                />

                <div className="flex flex-col gap-1.5">
                    <label
                        htmlFor="note"
                        className="text-sm font-medium text-ink"
                    >
                        {t("requests.form.noteLabel")}
                    </label>
                    <textarea
                        id="note"
                        name="note"
                        rows={3}
                        maxLength={500}
                        placeholder={t("requests.form.notePlaceholder")}
                        className="block w-full rounded-md border border-line-strong bg-surface px-3.5 py-2.5 text-base text-ink shadow-card placeholder:text-ink-subtle hover:border-ink-subtle focus:border-accent focus:outline-2 focus:-outline-offset-1 focus:outline-accent"
                    />
                    {errors.note && (
                        <FieldError id="note-error">
                            {errors.note}
                        </FieldError>
                    )}
                </div>

                {/* The honeypot: off screen, out of the tab order, and told to assistive technology to be skipped. */}
                <div
                    aria-hidden="true"
                    className="absolute -left-[9999px] h-px w-px overflow-hidden"
                >
                    <label htmlFor="website">
                        {t("requests.form.honeypotLabel")}
                    </label>
                    <input
                        id="website"
                        name="website"
                        type="text"
                        tabIndex={-1}
                        autoComplete="off"
                    />
                </div>

                {url && errors.url && (
                    <FieldError id="url-error">{errors.url}</FieldError>
                )}
        </>
    );
}

/** The error codes the request function answers with (deploy/vercel/lib/requests.js). */
const ERROR_CODES = [
    "invalid_url",
    "invalid_email",
    "not_found",
    "fork",
    "too_large",
    "github_unavailable",
    "limit_site",
    "limit_ip",
    "limit_email",
    "not_configured",
] as const;

type ErrorCode = (typeof ERROR_CODES)[number];

type FunctionAnswer =
    | { ok: true; published?: string; joined?: boolean; status_url?: string | null }
    | { ok: false; errors?: Record<string, string> };

/**
 * The form of the static site on Vercel: the same fields, sent as JSON to the request function, which writes the
 * request as an Issue of the owner's private repository. The answer is shown here: the link that follows the request,
 * or the reason it was refused (translated from the function's error code). A repository already published opens.
 */
function StaticRequestForm({ url }: Props) {
    const { t } = useI18n();
    const [errors, setErrors] = useState<FieldErrors>({});
    const [processing, setProcessing] = useState(false);
    const [result, setResult] = useState<{ message: string; statusUrl: string | null } | null>(null);

    function messageFor(code: string): string {
        return ERROR_CODES.includes(code as ErrorCode) ? t(`staticSite.form.errors.${code as ErrorCode}`) : t("staticSite.form.errors.failed");
    }

    async function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();

        const fields = Object.fromEntries(new FormData(event.currentTarget));

        setProcessing(true);
        setErrors({});
        setResult(null);

        try {
            const response = await fetch(staticSite()?.requestApi ?? "/api/request", {
                method: "POST",
                headers: { "Content-Type": "application/json", Accept: "application/json" },
                body: JSON.stringify({ ...fields, language: getLocale() }),
            });
            const answer = (await response.json()) as FunctionAnswer;

            if (answer.ok && answer.published) {
                setResult({ message: t("staticSite.form.published"), statusUrl: null });
                window.location.assign(answer.published);
            } else if (answer.ok) {
                setResult({ message: t(answer.joined ? "staticSite.form.joined" : "staticSite.form.sent"), statusUrl: answer.status_url ?? null });
            } else {
                const received = answer.errors ?? {};

                setErrors({
                    url: received.url !== undefined || received.form !== undefined ? messageFor(received.url ?? received.form) : undefined,
                    email: received.email !== undefined ? messageFor(received.email) : undefined,
                });
            }
        } catch {
            setErrors({ url: t("staticSite.form.errors.network") });
        } finally {
            setProcessing(false);
        }
    }

    return (
        <form onSubmit={submit} noValidate className="flex flex-col gap-4 text-left">
            <RequestFields url={url} errors={errors} />

            <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                <PrimaryButton size="lg" loading={processing}>
                    {processing ? t("requests.form.submitting") : t("requests.form.submit")}
                </PrimaryButton>
            </div>

            {result && (
                <div role="status" className="rounded-lg border border-line bg-surface-2 p-4 text-sm leading-6 text-ink">
                    <p>{result.message}</p>
                    {result.statusUrl && (
                        <a
                            href={result.statusUrl}
                            className="mt-2 inline-block font-medium break-all text-accent hover:text-accent-hover hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent"
                        >
                            {t("staticSite.form.follow")}: {window.location.origin}
                            {result.statusUrl}
                        </a>
                    )}
                </div>
            )}

            <p className="text-small text-ink-subtle">{t("requests.form.hint")}</p>
        </form>
    );
}
