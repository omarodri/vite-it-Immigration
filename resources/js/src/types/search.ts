export interface SearchResult {
    id: number;
    type: 'client' | 'case' | 'companion' | 'event' | 'todo' | 'scrum_task' | 'trash';
    label: string;
    description: string;
    route: string;
    /** Spec 75 — only sent for scrum_task results. */
    meta?: { completed?: boolean };
}

export interface SearchResponse {
    query: string;
    results: SearchResult[];
    totals: Record<string, number>;
}
