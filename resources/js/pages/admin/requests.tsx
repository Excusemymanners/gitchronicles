import { Form, Head } from "@inertiajs/react";
import { useState } from "react";
import Button from "@/components/button";
import { useI18n } from "@/hooks/use-i18n";
import AppLayout, { pageContainer } from "@/layouts/app-layout";
import { formatDate } from "@/lib/format";

type RequestRow = {
    id: number;
    full_name: string;
    url: string;
    state: string;
    state_label: string;
    note: string | null;
    reason: string | null;
    emails: string[];
    created_at: string;
    closed_at: string | null;
    /** The address of the repository's page, once it exists. */
    repository_path: string | null;
    token: string;
    can_reject: boolean;
    can_retry: boolean;
};

const focusRing =
    "focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent";

/**
 * The owner's list of repository requests (public server, administrators only): who asked for what and in which
 * state, with „Reject” (and a reason the requester is told) and „Retry” for a failed one.
 */
export default function AdminRequests({
    requests,
}: {
    requests: RequestRow[];
}) {
    const { t } = useI18n();

    return (
        <AppLayout>
            <Head title={t("requests.admin.title")} />

            <section className={`py-12 sm:py-16 ${pageContainer}`}>
                <h1 className="font-display text-title font-semibold text-ink">
                    {t("requests.admin.title")}
                </h1>
                <p className="mt-2 text-ink-muted">
                    {t("requests.admin.lead")}
                </p>

                {requests.length === 0 ? (
                    <p className="mt-8 rounded-lg border border-dashed border-line-strong px-6 py-12 text-center text-ink-muted">
                        {t("requests.admin.empty")}
                    </p>
                ) : (
                    <ul className="mt-8 flex flex-col gap-4">
                        {requests.map((row) => (
                            <RequestItem key={row.id} row={row} />
                        ))}
                    </ul>
                )}
            </section>
        </AppLayout>
    );
}

function RequestItem({ row }: { row: RequestRow }) {
    const { t } = useI18n();
    const [rejecting, setRejecting] = useState(false);

    return (
        <li className="rounded-xl border border-line bg-surface p-5 shadow-card">
            <div className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                <h2 className="font-display text-lg font-semibold break-words text-ink">
                    {row.full_name}
                </h2>
                <span className="rounded-sm bg-surface-2 px-2 py-0.5 text-xs font-medium text-ink-muted">
                    {row.state_label}
                </span>
            </div>

            <p className="mt-1 text-small text-ink-subtle">
                {formatDate(row.created_at)}
            </p>

            <dl className="mt-3 grid gap-2 text-sm">
                <div>
                    <dt className="inline text-ink-subtle">
                        {t("requests.admin.requestedBy")}:{" "}
                    </dt>
                    <dd className="inline text-ink">{row.emails.join(", ")}</dd>
                </div>
                {row.note && (
                    <div>
                        <dt className="inline text-ink-subtle">
                            {t("requests.admin.note")}:{" "}
                        </dt>
                        <dd className="inline text-ink">{row.note}</dd>
                    </div>
                )}
                {row.reason && (
                    <div>
                        <dt className="inline text-ink-subtle">
                            {t("requests.admin.reasonLabel")}:{" "}
                        </dt>
                        <dd className="inline text-ink">{row.reason}</dd>
                    </div>
                )}
            </dl>

            <div className="mt-4 flex flex-wrap items-center gap-x-4 gap-y-2 text-sm font-medium">
                <a
                    href={`/requests/${row.token}`}
                    className={`rounded-md text-accent hover:underline ${focusRing}`}
                >
                    {t("requests.admin.openStatus")}
                </a>
                {row.repository_path !== null && (
                    <a
                        href={row.repository_path}
                        className={`rounded-md text-accent hover:underline ${focusRing}`}
                    >
                        {t("requests.admin.openRepository")}
                    </a>
                )}
                {row.can_retry && (
                    <Form
                        action={`/admin/requests/${row.id}/retry`}
                        method="post"
                    >
                        <Button variant="secondary" size="sm" type="submit">
                            {t("requests.admin.retry")}
                        </Button>
                    </Form>
                )}
                {row.can_reject && !rejecting && (
                    <Button
                        variant="secondary"
                        size="sm"
                        type="button"
                        onClick={() => setRejecting(true)}
                    >
                        {t("requests.admin.reject")}
                    </Button>
                )}
            </div>

            {rejecting && (
                <Form
                    action={`/admin/requests/${row.id}/reject`}
                    method="post"
                    className="mt-4 flex flex-col gap-3"
                >
                    <label
                        htmlFor={`reason-${row.id}`}
                        className="text-sm font-medium text-ink"
                    >
                        {t("requests.admin.rejectReason")}
                    </label>
                    <textarea
                        id={`reason-${row.id}`}
                        name="reason"
                        rows={2}
                        maxLength={500}
                        className="block w-full rounded-md border border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:border-accent focus:outline-2 focus:-outline-offset-1 focus:outline-accent"
                    />
                    <div className="flex gap-3">
                        <Button variant="primary" size="sm" type="submit">
                            {t("requests.admin.rejectConfirm")}
                        </Button>
                        <Button
                            variant="secondary"
                            size="sm"
                            type="button"
                            onClick={() => setRejecting(false)}
                        >
                            {t("requests.admin.cancel")}
                        </Button>
                    </div>
                </Form>
            )}
        </li>
    );
}
