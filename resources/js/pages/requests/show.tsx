import { Head, Link, usePoll } from "@inertiajs/react";
import { useEffect } from "react";
import { useI18n } from "@/hooks/use-i18n";
import AppLayout, { pageContainer } from "@/layouts/app-layout";
import { formatDate } from "@/lib/format";

type Props = {
    request: {
        full_name: string;
        url: string;
        state:
            | "received"
            | "claimed"
            | "processing"
            | "published"
            | "failed"
            | "rejected";
        state_label: string;
        reason: string | null;
        is_open: boolean;
        created_at: string;
        closed_at: string | null;
        /** The address of the repository's page, once it exists. */
        repository_path: string | null;
    };
};

const focusRing =
    "focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent";

/**
 * The status page of one repository request (the address is in the requester's mail). It says what is really
 * happening, in plain words, and follows the request every 10 seconds while it is open. It never shows an email.
 */
export default function RequestStatus({ request }: Props) {
    const { t } = useI18n();
    const { start, stop } = usePoll(
        10000,
        { only: ["request"] },
        { autoStart: false },
    );

    useEffect(() => {
        if (request.is_open) {
            start();
        } else {
            stop();
        }
    }, [request.is_open, start, stop]);

    return (
        <AppLayout>
            <Head
                title={`${t("requests.status.title")} · ${request.full_name}`}
            >
                <meta head-key="robots" name="robots" content="noindex" />
            </Head>

            <section
                className={`mx-auto w-full max-w-2xl py-12 sm:py-16 ${pageContainer}`}
            >
                <p className="text-sm font-medium text-accent">
                    {t("requests.status.title")}
                </p>
                <h1 className="mt-3 font-display text-title font-semibold break-words text-ink">
                    {request.full_name}
                </h1>

                <div
                    role="status"
                    className="mt-8 rounded-xl border border-line bg-surface p-5 shadow-card"
                >
                    <p className="font-display text-lg font-semibold text-ink">
                        {request.state_label}
                    </p>
                    <p className="mt-2 text-base leading-7 text-ink-muted">
                        {t(`requests.status.states.${request.state}`)}
                    </p>
                    {request.reason && (
                        <p className="mt-3 text-sm text-ink">
                            <span className="font-medium">
                                {t("requests.status.reason")}:
                            </span>{" "}
                            {request.reason}
                        </p>
                    )}
                </div>

                <dl className="mt-6 grid grid-cols-2 gap-4 text-sm">
                    <div>
                        <dt className="text-small text-ink-subtle">
                            {t("requests.status.requested")}
                        </dt>
                        <dd className="mt-1 text-ink">
                            {formatDate(request.created_at)}
                        </dd>
                    </div>
                    {request.closed_at && (
                        <div>
                            <dt className="text-small text-ink-subtle">
                                {t("requests.status.closed")}
                            </dt>
                            <dd className="mt-1 text-ink">
                                {formatDate(request.closed_at)}
                            </dd>
                        </div>
                    )}
                </dl>

                <div className="mt-8 flex flex-wrap items-center gap-x-5 gap-y-3 text-sm font-medium">
                    {request.repository_path !== null && (
                        <Link
                            href={request.repository_path}
                            className={`rounded-md text-accent hover:underline ${focusRing}`}
                        >
                            {t("requests.status.open")}
                        </Link>
                    )}
                    <a
                        href={request.url}
                        target="_blank"
                        rel="noreferrer"
                        className={`rounded-md text-ink-muted hover:text-ink ${focusRing}`}
                    >
                        {t("requests.status.openOnGitHub")}
                        <span className="sr-only">
                            {" "}
                            {t("common.opensInNewTab")}
                        </span>
                    </a>
                    <Link
                        href="/"
                        className={`rounded-md text-ink-muted hover:text-ink ${focusRing}`}
                    >
                        {t("requests.status.home")}
                    </Link>
                </div>

                <p className="mt-8 text-small text-ink-subtle">
                    {t("requests.status.keepLink")}
                </p>
            </section>
        </AppLayout>
    );
}
