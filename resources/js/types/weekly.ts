import type { RepositoryCard } from '@/types/home';

/** Starea cererii unui repository din top care nu e încă documentat (RequestState în Laravel). */
export type WeeklyRequestState = 'received' | 'claimed' | 'processing' | 'published' | 'failed' | 'rejected';

/** Un loc din „Top săptămânal” (WeeklyController): ce spunea clasamentul în săptămâna aceea. */
export type WeeklyEntry = {
    position: number;
    full_name: string;
    github_url: string;
    description: string | null;
    language: string | null;
    /** Stelele din ziua alegerii. */
    stars: number;
    /** Stelele câștigate în cele 7 zile dinainte; `null` când nu exista încă o notare de acum o săptămână. */
    growth: number | null;
    /** Cardul repository-ului documentat de GitChronicle; `null` până e publicat. */
    repository: RepositoryCard | null;
    /** Cât a înaintat cererea lui, cât timp nu e documentat; `null` când nu s-a trimis nicio cerere. */
    request_state: WeeklyRequestState | null;
};
