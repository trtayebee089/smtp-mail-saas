<script setup lang="ts">
import type { IconName } from '~/utils/icons';
defineProps<{ label: string; value: number | null; sub?: string; tone?: 'ok' | 'bad' | 'warn'; icon?: IconName; decimals?: number; suffix?: string; to?: string }>();
const NuxtLink = resolveComponent('NuxtLink');
</script>

<template>
  <component :is="to ? NuxtLink : 'div'" :to="to" :class="['card kpi', tone ?? '', { 'kpi-link': !!to }]" data-stagger>
    <span v-if="icon" class="kpi-icon"><Icon :name="icon" :size="17" /></span>
    <div class="kpi-label">{{ label }}</div>
    <div class="kpi-value"><CountUp :value="value" :decimals="decimals" :suffix="suffix" /></div>
    <div v-if="sub" class="kpi-sub">{{ sub }}</div>
  </component>
</template>
