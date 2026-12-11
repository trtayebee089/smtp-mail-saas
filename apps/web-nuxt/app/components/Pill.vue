<script setup lang="ts">
const TONE: Record<string, string> = {
  active: 'ok', pass: 'ok', ok: 'ok', succeeded: 'ok', complete: 'ok', enabled: 'ok', implicit_ok: 'ok', starttls_ok: 'ok',
  warning: 'warn', warn: 'warn', partial: 'warn', paused: 'warn', limited: 'warn', waiting_provider: 'info', pending: 'neutral',
  failed: 'bad', fail: 'bad', suspended: 'bad', disabled: 'neutral', cancelled: 'neutral', not_offered: 'bad',
  provisioning: 'info', testing: 'info', configuring: 'info', running: 'info', queued: 'accent', in_progress: 'info',
  unknown: 'neutral', not_started: 'neutral', not_ready: 'neutral', not_attempted: 'neutral',
};
const LIVE = new Set(['provisioning', 'testing', 'running', 'waiting_provider', 'in_progress', 'configuring']);
const props = defineProps<{ value?: string | null; label?: string }>();
const v = computed(() => props.value ?? 'unknown');
</script>

<template>
  <span :class="['pill', TONE[v] ?? '', LIVE.has(v) ? 'live' : '']">{{ label ?? v.replace(/_/g, ' ') }}</span>
</template>
