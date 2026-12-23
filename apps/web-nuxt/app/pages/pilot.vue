<script setup lang="ts">
const root = ref<HTMLDivElement | null>(null);
const TABS = [['report', 'Pilot report'], ['placement', 'Placement tests'], ['seeds', 'Seed inboxes']] as const;
const tab = ref<(typeof TABS)[number][0]>('report');
usePageEnter(root, () => tab.value);
</script>

<template>
  <div ref="root" class="page stack" style="gap: 16px">
    <PageHero icon="gauge" title="Pilot &amp; placement" text="Measure where mail lands with your own seed inboxes, compare mail servers against the go/no-go checks, and see what scaling would take." />
    <div class="tabs" data-stagger style="margin-bottom: 0">
      <button v-for="[k, l] in TABS" :key="k" :class="tab === k ? 'on' : ''" @click="tab = k">{{ l }}</button>
    </div>
    <PilotReport v-if="tab === 'report'" />
    <PilotPlacement v-else-if="tab === 'placement'" />
    <PilotSeeds v-else />
  </div>
</template>
