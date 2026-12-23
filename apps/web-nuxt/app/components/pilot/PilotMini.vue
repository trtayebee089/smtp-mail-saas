<script setup lang="ts">
defineProps<{ label: string; v: number | null; sub?: string; suffix?: string; decimals?: number }>();
</script>

<template>
  <div><div class="muted small">{{ label }}</div><div style="font-size: 20px; font-weight: 650"><CountUp :value="v" :suffix="suffix" :decimals="decimals" /></div><div v-if="sub" class="muted small">{{ sub }}</div></div>
</template>
