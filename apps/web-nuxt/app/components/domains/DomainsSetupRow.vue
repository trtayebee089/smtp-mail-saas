<script setup lang="ts">
import type { IconName } from '~/utils/icons';
defineProps<{ icon: IconName; label: string; value: string; detail: string; ok: boolean }>();
</script>

<template>
  <div :class="['setup-row', ok ? 'ok' : 'warn']">
    <div class="setup-ic"><Icon :name="icon" /></div>
    <div style="min-width: 0">
      <div class="muted small">{{ label }}</div>
      <div style="font-weight: 600">{{ value }}</div>
      <div v-if="detail" class="muted small">{{ detail }}</div>
      <slot />
    </div>
  </div>
</template>
