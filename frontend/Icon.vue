<script setup lang="ts">
defineProps<{ name: string, size?: number }>()
const paths: Record<string,string> = {
  person:'M16 8a4 4 0 1 1-8 0 4 4 0 0 1 8 0ZM4 21a8 6 0 0 1 16 0',
  people:'M13 8a4 4 0 1 1-8 0 4 4 0 0 1 8 0ZM2 20a7 6 0 0 1 14 0M16 4a4 4 0 0 1 0 8M17 14q5 1 5 6',
  settings:'M10 3h4l.6 2.2 1.8 1.1 2.3-.6 2 3.5-1.6 1.6v2.4l1.6 1.6-2 3.5-2.3-.6-1.8 1.1L14 21h-4l-.6-2.2-1.8-1.1-2.3.6-2-3.5 1.6-1.6v-2.4L3.3 9.2l2-3.5 2.3.6 1.8-1.1ZM15.3 12a3.3 3.3 0 1 1-6.6 0 3.3 3.3 0 1 1 6.6 0',
  expand:'M4 10V4h6m4 0h6v6m0 4v6h-6m-4 0H4v-6',
  shrink:'M4 10h6V4m4 0v6h6m0 4h-6v6m-4 0v-6H4',
  expense: 'M6 18 18 6M7 6h11v11',
  income: 'M18 6 6 18M17 18H6V7',
  transfer: 'M3 7h17l-4-4M21 17H4l4 4',
  exchange: 'M20 10a8.2 8.2 0 0 0-14-4L3 9m0-5v5h5m-4 5a8.2 8.2 0 0 0 14 4l3-3m0 5v-5h-5',
  add: 'M12 5v14M5 12h14',
  addBox: 'M7.5 12h9M12 7.5v9M7 3h10q4 0 4 4v10q0 4-4 4H7q-4 0-4-4V7q0-4 4-4Z',
  list: 'M8 5h13M8 12h13M8 19h13M3 5h.4M3 12h.4M3 19h.4',
  sheet: 'M5 3h14v18l-3-2-4 2-4-2-3 2ZM9 8h6m-6 4h6m-6 4h3',
  graph: 'M3 20h18M6 16V9m6 7V4m6 12v-6',
  catalog: 'M4 4h6v6H4Zm10 0h6v6h-6ZM4 14h6v6H4Zm10 0h6v6h-6Z',
  history: 'M3 5v5h5M3.5 10A9 9 0 1 1 5 18M12 7v5l3 2',
  time: 'M21 12a9 9 0 1 1-18 0 9 9 0 1 1 18 0M12 7v5l3 2',
  calendar: 'M7 3v4m10-4v4M3 10h18M6 5h12q3 0 3 3v10q0 3-3 3H6q-3 0-3-3V8q0-3 3-3ZM8 14h.1m4 0h.1m4 0h.1M8 17h.1m4 0h.1',
  prev: 'm14.5 5-7 7 7 7', next:'m9 5 7 7-7 7', down:'m6 9 6 6 6-6', up: 'm6 15 6-6 6 6',
  check: 'm4 12 5 5L20 6', close: 'm6 6 12 12M6 18 18 6',
  search: 'M17.5 10.5a7 7 0 1 1-14 0 7 7 0 0 1 14 0Zm-2 5 5 5',
  sun: 'M16 12a4 4 0 1 1-8 0 4 4 0 0 1 8 0ZM12 2v2m0 16v2M2 12h2m16 0h2M5 5l1.5 1.5m11 11L19 19m0-14-1.5 1.5m-11 11L5 19',
  moon:'M20.7 14a9 9 0 0 1-10.8-11A9 9 0 1 0 20.7 14Z',
  eye: 'M2 12Q12-3 22 12 12 27 2 12ZM15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0',
  mask: 'm3 3 18 18M4.8 8.8 2 12q6 9 14 5M8 6q8-3 14 6l-2.7 3.1M9 10a3.4 3.4 0 0 0 5 5',
  filter: 'M3 7h4m5 0h9M3 17h10m5 0h3M12 7a2.5 2.5 0 1 1-5 0 2.5 2.5 0 0 1 5 0ZM18 17a2.5 2.5 0 1 1-5 0 2.5 2.5 0 0 1 5 0Z',
  wallet: 'M20 8H5a2 2 0 0 1-.4-4L17 2.5V8M3 6v12q0 3 3 3h14V8m1 5h-5a2 2 0 0 0 0 4h5Z',
  bank:'m2 9 10-6 10 6ZM5 12v6m5-6v6m4-6v6m5-6v6M3 21h18',
  folder: 'M3 6q0-2 2-2h5l2.5 3H19q2 0 2 2v9q0 2-2 2H5q-2 0-2-2ZM3 10h18',
  tag: 'M4 4h9l8 8-9 9-8-8ZM9 9h.1',
  split: 'M5 4h14M5 20h14M4 8h16v8H4ZM15 8v8',
  edit: 'm4 16 12-12 4 4L8 20H4Zm10-10 4 4',
  copy:'M9 9h11v12H9ZM5 15H3V3h11v2',
  cal: 'M5 3h14v18H5ZM8 7h8M8 12h.1m3.9 0h.1m3.9 0h.1M8 16h.1m3.9 0h.1m3.9 0h.1',
  undo:'M4 9h10a6 6 0 0 1 0 12h-2M9 4 4 9l5 5',
  lock:'M5 10h14v11H5Zm3 0V7a4 4 0 1 1 8 0v3m-4 4v3',
  key:'M14 10a6 6 0 1 0-4 4l3 3h3v3h5v-4ZM8 8h.01',
  logout:'M10 4H4v16h6M9 12h12l-5-5m5 5-5 5',
  upload:'M12 16V3m-5 5 5-5 5 5M4 16v4h16v-4',
  image:'M5 3h14q2 0 2 2v14q0 2-2 2H5q-2 0-2-2V5q0-2 2-2ZM3 17l5-5 4 4 4-4 5 5M15 8a1.5 1.5 0 1 1-3 0 1.5 1.5 0 1 1 3 0',
  grip:'M9 6h.1M9 12h.1M9 18h.1M15 6h.1M15 12h.1M15 18h.1',
  download:'M12 3v12m-5-5 5 5 5-5M4 16v4h16v-4',
  enter:'M20 6v8H4m5-5-5 5 5 5',
  menu:'M4 6h16M4 12h16M4 18h16',
  more:'M5 12h.5m6.25 0h.5m6.25 0h.5',
  compass:'M21 12a9 9 0 1 1-18 0 9 9 0 1 1 18 0ZM9 9l7-2-2 7-7 2Z',
  star:'m12 3 3 6 6 1-4.5 4.5 1 6L12 18l-5.5 2.5 1-6L3 10l6-1Z',
  percent:'M5 19 19 5M9 7a2 2 0 1 1-4 0 2 2 0 0 1 4 0Zm10 10a2 2 0 1 1-4 0 2 2 0 0 1 4 0Z',
}
</script>

<template>
  <svg class="icon" :width="size ?? 18" :height="size ?? 18" viewBox="0 0 24 24" fill="none" stroke="currentColor" :stroke-width="name==='more'||name==='grip'?3.2:1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
    <path :d="paths[name] || paths.wallet" />
  </svg>
</template>
