import { Form } from "@inertiajs/react";
import PrimaryButton from "@/components/primary-button";
import TextField, { FieldError } from "@/components/text-field";
import { useI18n } from "@/hooks/use-i18n";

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
