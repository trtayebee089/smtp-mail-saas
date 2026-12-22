<script setup lang="ts">
/** Intro card at the top of a page, in the same style as the Dashboard greeting. The slot holds the page's main actions. */
import type { IconName } from '~/utils/icons';
defineProps<{ icon: IconName; title: string; text: string }>();
</script>

<template>
  <div class="card dash-hero page-hero" data-stagger>
    <span class="hero-icon"><Icon :name="icon" :size="20" /></span>
    <div style="min-width: 0; flex: 1 1 320px"><h2>{{ title }}</h2><div class="dash-hero-sub">{{ text }}</div></div>
    <div v-if="$slots.default" class="row wrap"><slot /></div>
  </div>
</template>
