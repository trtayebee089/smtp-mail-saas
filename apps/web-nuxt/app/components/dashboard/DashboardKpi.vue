<script setup lang="ts">
import type { IconName } from '~/utils/icons';
defineProps<{ label: string; value: number | null; sub?: string; tone?: 'ok' | 'bad' | 'warn'; icon?: IconName; decimals?: number; suffix?: string }>();
</script>

<template>
  <div :class="['card kpi', tone ?? '']" data-stagger>
    <div class="kpi-label"><Icon v-if="icon" :name="icon" :size="14" />{{ label }}</div>
    <div class="kpi-value"><CountUp :value="value" :decimals="decimals" :suffix="suffix" /></div>
    <div v-if="sub" class="kpi-sub">{{ sub }}</div>
  </div>
</template>
