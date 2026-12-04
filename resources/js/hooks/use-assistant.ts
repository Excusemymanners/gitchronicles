import { useHttp, usePage } from '@inertiajs/react';
import type { HttpResponse } from '@inertiajs/core';
import { useCallback, useRef, useState } from 'react';
import { pluralize, translate } from '@/lib/i18n';
import { isStaticSite } from '@/lib/static-site';
import type { AssistantReply } from '@/types';

/** Lungimile acceptate de server pentru o întrebare (AskAssistantRequest). */
export const MIN_QUESTION_LENGTH = 3;
export const MAX_QUESTION_LENGTH = 1000;

/** Câte mesaje anterioare trimitem cu fiecare întrebare, și cât de lung poate fi fiecare (limitele serverului). */
const MAX_HISTORY_MESSAGES = 6;
const MAX_HISTORY_CHARACTERS = 4000;

/** Un mesaj din conversație: întrebarea vizitatorului sau răspunsul asistentului. */
export type AssistantMessage =
    | { id: number; role: 'user'; content: string }
    | { id: number; role: 'assistant'; reply: AssistantReply };

type HistoryEntry = { role: 'user'; content: string };

type Payload = { question: string; history: HistoryEntry[] };

/** O întrebare care nu a primit răspuns: mesajul de afișat și ce trimitem din nou la „Încearcă din nou”. */
type FailedQuestion = { message: string; payload: Payload };

/**
 * Conversația cu asistentul unui repository, ținută doar în componenta care folosește hook-ul
 * (nu se salvează nicăieri; la reîncărcarea paginii începe din nou).
 *
 * Fiecare întrebare pleacă cu useHttp (o cerere JSON obișnuită, nu o vizită Inertia, cu tokenul CSRF
 * din cookie-ul XSRF-TOKEN), împreună cu ultimele 6 întrebări ale vizitatorului, ca asistentul să înțeleagă întrebările
 * de continuare. Hook-ul nu desenează nimic: AssistantBar și AssistantThread îl primesc ca prop,
 * așa că pot fi puse oriunde (pagina „Asistent” sau bara de jos a oricărei pagini).
 */
export function useAssistant(repositoryId: number) {
    const http = useHttp<Payload, AssistantReply>({ question: '', history: [] });
    const [messages, setMessages] = useState<AssistantMessage[]>([]);
    const [failure, setFailure] = useState<FailedQuestion | null>(null);
    const nextId = useRef(1);
    // On the static site (no server), the answers to the suggested questions, written at export time (Assistant page only).
    const staticAnswers = usePage<{ static_answers?: StaticAnswer[] }>().props.static_answers;

    const send = useCallback(
        (payload: Payload) => {
            setFailure(null);

            if (isStaticSite()) {
                answerStatically(payload, staticAnswers, repositoryId, {
                    reply: (reply) => setMessages((current) => [...current, { id: nextId.current++, role: 'assistant', reply }]),
                    fail: (message) => setFailure({ message, payload }),
                });

                return;
            }

            http.setData(payload);

            // Erorile ajung prin callback-uri; promisiunea respinsă nu mai are nimic de spus.
            http.post(`/repositories/${repositoryId}/assistant`, {
                onSuccess: (reply) => {
                    setMessages((current) => [...current, { id: nextId.current++, role: 'assistant', reply }]);
                },
                onError: (errors) => {
                    setFailure({ message: Object.values(errors)[0] ?? translate('assistant.errors.generic'), payload });
                },
                onHttpException: (response) => {
                    setFailure({ message: messageForStatus(response), payload });
                },
                onNetworkError: () => {
                    setFailure({ message: translate('assistant.errors.network'), payload });
                },
            }).catch(() => {});
        },
        [http, repositoryId, staticAnswers],
    );

    /** Trimite o întrebare. Întoarce `false` când nu poate (prea scurtă sau un răspuns e încă în lucru). */
    const ask = useCallback(
        (question: string): boolean => {
            const trimmed = question.trim();

            if (trimmed.length < MIN_QUESTION_LENGTH || trimmed.length > MAX_QUESTION_LENGTH || http.processing) {
                return false;
            }

            // Doar întrebările vizitatorului: serverul nu acceptă răspunsuri trimise din browser.
            const history = messages
                .filter((message) => message.role === 'user')
                .slice(-MAX_HISTORY_MESSAGES)
                .map((message) => ({ role: 'user' as const, content: message.content.slice(0, MAX_HISTORY_CHARACTERS) }));

            setMessages((current) => [...current, { id: nextId.current++, role: 'user', content: trimmed }]);
            send({ question: trimmed, history });

            return true;
        },
        [http.processing, messages, send],
    );

    /** Trimite din nou întrebarea care nu a primit răspuns. */
    const retry = useCallback(() => {
        if (failure !== null && !http.processing) {
            send(failure.payload);
        }
    }, [failure, http.processing, send]);

    /** Începe o conversație nouă. */
    const clear = useCallback(() => {
        http.cancel();
        setMessages([]);
        setFailure(null);
    }, [http]);

    /** A link that opens the Assistant page and asks this question (the page reads `?ask=`). */
    const questionLink = useCallback(
        (question: string): string => `${window.location.origin}/repositories/${repositoryId}/assistant?ask=${encodeURIComponent(question)}`,
        [repositoryId],
    );

    return {
        questionLink,
        messages,
        isAsking: http.processing,
        error: failure?.message ?? null,
        ask,
        retry,
        clear,
    };
}

/** Ce întoarce useAssistant: îl primesc AssistantBar și AssistantThread. */
export type Assistant = ReturnType<typeof useAssistant>;

/** Mesajul pentru un răspuns cu eroare de la server, pe înțelesul oricui. */
function messageForStatus(response: HttpResponse): string {
    if (response.status === 429) {
        // Limita întregului site vine cu mesajul ei; limita vizitatorului, fără mesaj.
        const message = serverMessage(response);

        if (message !== null) {
            return message;
        }

        const seconds = Number(response.headers['retry-after']);
        const minutes = Number.isFinite(seconds) && seconds > 0 ? Math.ceil(seconds / 60) : null;

        return minutes === null ? translate('assistant.errors.tooMany') : translate('assistant.errors.tooManyWait', { minutes: pluralize('minutes', minutes) });
    }

    if (response.status === 419) {
        return translate('assistant.errors.expired');
    }

    if (response.status === 409) {
        return serverMessage(response) ?? translate('assistant.errors.notReady');
    }

    return translate('assistant.errors.failed');
}

/** Mesajul trimis de server în JSON ({"message": "..."}), dacă există. */
function serverMessage(response: HttpResponse): string | null {
    try {
        const body: unknown = JSON.parse(response.data);

        return typeof body === 'object' && body !== null && 'message' in body && typeof body.message === 'string' ? body.message : null;
    } catch {
        return null;
    }
}

/** A suggested question and the reply the retrieval-only assistant gave at export time (App\\StaticSite\\SiteExporter). */
type StaticAnswer = { question: string; reply: AssistantReply };

/**
 * The static site cannot ask the server. On the Assistant page the suggested questions get the reply written at export
 * time; any other question gets the note that free questions work in the live app. From another page (no answers
 * there) the question opens the Assistant page, which asks it again (`?ask=`).
 */
function answerStatically(
    payload: Payload,
    answers: StaticAnswer[] | undefined,
    repositoryId: number,
    show: { reply: (reply: AssistantReply) => void; fail: (message: string) => void },
): void {
    if (answers === undefined) {
        window.location.assign(`/repositories/${repositoryId}/assistant?ask=${encodeURIComponent(payload.question)}`);

        return;
    }

    const asked = payload.question.trim().toLowerCase();
    const found = answers.find((answer) => answer.question.trim().toLowerCase() === asked);

    if (found === undefined) {
        show.fail(translate('staticSite.assistant.freeQuestions'));
    } else {
        show.reply(found.reply);
    }
}
