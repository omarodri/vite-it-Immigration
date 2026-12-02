<template>
    <div class="panel mt-5">
        <div class="flex items-center justify-between mb-5">
            <h5 class="font-semibold text-lg dark:text-white-light">{{ $t('calendar_sync.title') }}</h5>
        </div>

        <div v-if="loading && !status" class="flex justify-center py-8">
            <span class="animate-spin border-4 border-primary border-l-transparent rounded-full w-10 h-10 inline-block"></span>
        </div>

        <div v-else class="space-y-4">
            <!-- One row per provider (Google Calendar, Microsoft Outlook) -->
            <div
                v-for="p in providers"
                :key="p.key"
                class="flex items-center justify-between p-4 rounded-lg border border-gray-200 dark:border-gray-700"
            >
                <div class="flex items-center gap-4">
                    <div class="w-10 h-10 rounded-full flex items-center justify-center shrink-0" :class="p.badgeBg">
                        <span class="font-bold text-sm" :class="p.badgeText">{{ p.initial }}</span>
                    </div>
                    <div>
                        <p class="font-semibold text-gray-800 dark:text-gray-200">{{ $t(p.label) }}</p>
                        <p v-if="state(p.key).connected" class="text-xs text-success">{{ $t('calendar_sync.connected') }}</p>
                        <p v-else-if="state(p.key).sync_status === 'reauth_required'" class="text-xs text-warning">
                            {{ $t('calendar_sync.reauth_required') }}
                        </p>
                        <p v-else class="text-xs text-gray-400">{{ $t('calendar_sync.not_connected') }}</p>
                        <p v-if="state(p.key).last_pull_at" class="text-xs text-gray-400 mt-0.5">
                            {{ $t('calendar_sync.last_sync') }}: {{ formatDate(state(p.key).last_pull_at!) }}
                        </p>
                        <p v-if="state(p.key).sync_status === 'error'" class="text-xs text-danger mt-0.5">
                            {{ errorText(state(p.key).last_error_code) }}
                        </p>
                    </div>
                </div>
                <div class="shrink-0 ml-4 flex flex-col gap-2 items-end">
                    <button
                        v-if="state(p.key).sync_status === 'error'"
                        type="button"
                        class="btn btn-outline-warning btn-sm"
                        :disabled="loading"
                        @click="retry(p.key)"
                    >
                        {{ $t('calendar_sync.retry') }}
                    </button>
                    <!-- A failing connection still holds a token: it must be possible to disconnect it -->
                    <button
                        v-if="state(p.key).connected || state(p.key).sync_status === 'error'"
                        type="button"
                        class="btn btn-outline-danger btn-sm"
                        :disabled="loading"
                        @click="disconnect(p.key)"
                    >
                        {{ $t('calendar_sync.disconnect') }}
                    </button>
                    <button
                        v-else-if="state(p.key).sync_status !== 'error'"
                        type="button"
                        class="btn btn-sm"
                        :class="state(p.key).sync_status === 'reauth_required' ? 'btn-warning' : 'btn-outline-primary'"
                        :disabled="loading || !state(p.key).credentials_configured"
                        @click="connect(p.key)"
                    >
                        {{ state(p.key).sync_status === 'reauth_required' ? $t('calendar_sync.reconnect') : $t('calendar_sync.connect') }}
                    </button>
                </div>
            </div>

            <p class="text-xs text-gray-400 text-center pt-1">{{ $t('calendar_sync.sync_every_15_min') }}</p>
        </div>
    </div>
</template>

<script lang="ts" setup>
import { ref, onMounted } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute } from 'vue-router'
import Swal from 'sweetalert2'
import {
    calendarSyncService,
    type CalendarConnectionStatus,
    type CalendarProvider,
    type CalendarProviderStatus,
} from '@/services/calendarSyncService'
import { formatDate } from '@/utils/formatters'

const { t } = useI18n()
const route = useRoute()

const status = ref<CalendarConnectionStatus | null>(null)
const loading = ref(false)

const providers: { key: CalendarProvider; label: string; initial: string; badgeBg: string; badgeText: string }[] = [
    { key: 'google', label: 'calendar_sync.google_calendar', initial: 'G', badgeBg: 'bg-danger/10', badgeText: 'text-danger' },
    { key: 'microsoft', label: 'calendar_sync.microsoft_outlook', initial: 'O', badgeBg: 'bg-info/10', badgeText: 'text-info' },
]

const EMPTY_STATE: CalendarProviderStatus = {
    credentials_configured: false,
    connected: false,
    sync_status: null,
    last_pull_at: null,
    last_push_at: null,
    last_error_code: null,
}

function state(provider: CalendarProvider): CalendarProviderStatus {
    return status.value?.[provider] ?? EMPTY_STATE
}

/** Spec 76 F0 — the API only sends enumerated error codes (never provider messages). */
function errorText(code: string | null): string {
    return code === 'throttled' ? t('calendar_sync.error_throttled') : t('calendar_sync.error_generic_sync')
}

onMounted(async () => {
    await fetchStatus()

    const connected = route.query.calendar_connected as string
    if (connected) {
        const providerName = connected === 'google'
            ? t('calendar_sync.google_calendar')
            : t('calendar_sync.microsoft_outlook')
        Swal.fire({
            icon: 'success',
            title: t('calendar_sync.connected_success', { provider: providerName }),
            timer: 3000,
            showConfirmButton: false,
        })
    }

    // Spec 76 F0 (SEC-9): the callback only sends enumerated codes; anything else
    // (e.g. a crafted link) falls back to the generic message — never shown as-is.
    const calendarError = route.query.calendar_error as string
    if (calendarError) {
        const known = ['oauth_denied', 'state_mismatch', 'token_exchange_failed', 'tenant_not_configured']
        Swal.fire({
            icon: 'error',
            title: t('calendar_sync.connect_error'),
            text: t(known.includes(calendarError) ? `calendar_sync.error_${calendarError}` : 'calendar_sync.error_generic'),
        })
    }
})

async function fetchStatus() {
    loading.value = true
    try {
        status.value = await calendarSyncService.getStatus()
    } catch {
        // non-critical
    } finally {
        loading.value = false
    }
}

async function connect(provider: CalendarProvider) {
    loading.value = true
    try {
        // Spec 76 F0 (D1): every connection goes through the user's own Microsoft/Google sign-in.
        const response = await calendarSyncService.getRedirectUrl(provider)
        window.location.href = response.url
    } catch {
        Swal.fire({ icon: 'error', title: t('calendar_sync.connect_error') })
        loading.value = false
    }
}

async function retry(provider: CalendarProvider) {
    loading.value = true
    try {
        await calendarSyncService.retry(provider)
        await fetchStatus()
        Swal.fire({
            icon: 'success',
            title: t('calendar_sync.retry_success'),
            timer: 2000,
            showConfirmButton: false,
        })
    } catch (e: any) {
        if (e?.response?.data?.error === 'reauth_required') {
            await fetchStatus()
            Swal.fire({ icon: 'warning', title: t('calendar_sync.reauth_required') })
        } else {
            Swal.fire({ icon: 'error', title: t('calendar_sync.connect_error') })
        }
    } finally {
        loading.value = false
    }
}

async function disconnect(provider: CalendarProvider) {
    const result = await Swal.fire({
        title: t('calendar_sync.confirm_disconnect'),
        text: t('calendar_sync.disconnect_warning'),
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: t('calendar_sync.confirm'),
        cancelButtonText: t('calendar_sync.cancel'),
        confirmButtonColor: '#e7515a',
    })

    if (!result.isConfirmed) return

    loading.value = true
    try {
        await calendarSyncService.disconnect(provider)
        await fetchStatus()
        Swal.fire({
            icon: 'success',
            title: t('calendar_sync.disconnected'),
            timer: 2000,
            showConfirmButton: false,
        })
    } catch {
        Swal.fire({ icon: 'error', title: t('calendar_sync.connect_error') })
    } finally {
        loading.value = false
    }
}
</script>
