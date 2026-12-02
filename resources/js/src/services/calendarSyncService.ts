import api from './api';

export type CalendarProvider = 'google' | 'microsoft';

export interface CalendarProviderStatus {
    credentials_configured: boolean;
    /** Spec 76 F0: true only with an active sync AND a stored token. */
    connected: boolean;
    sync_status: 'active' | 'error' | 'paused' | 'reauth_required' | null;
    last_pull_at: string | null;
    last_push_at: string | null;
    /** Enumerated code (e.g. sync_failed, throttled, invalid_grant) — never a provider message. */
    last_error_code: string | null;
}

export interface CalendarConnectionStatus {
    google: CalendarProviderStatus;
    microsoft: CalendarProviderStatus;
}

export const calendarSyncService = {
    async getStatus(): Promise<CalendarConnectionStatus> {
        const { data } = await api.get('/calendar-oauth/status');
        return data;
    },

    async getRedirectUrl(provider: 'google' | 'microsoft'): Promise<{ url: string }> {
        const { data } = await api.get(`/calendar-oauth/${provider}/redirect`);
        return data;
    },

    async disconnect(provider: 'google' | 'microsoft'): Promise<void> {
        await api.post(`/calendar-oauth/${provider}/disconnect`);
    },

    async triggerPull(): Promise<{ pulled: boolean; providers?: string[] }> {
        const { data } = await api.post('/calendar-oauth/pull');
        return data;
    },

    async retry(provider: 'google' | 'microsoft'): Promise<{ success: boolean; pulled_at?: string; error?: string }> {
        const { data } = await api.post(`/calendar-oauth/${provider}/retry`);
        return data;
    },

    async pullOnDemand(): Promise<{ pulled: boolean; providers?: string[]; reason?: string }> {
        const { data } = await api.post('/calendar-oauth/pull');
        return data;
    },
};
