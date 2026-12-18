<script setup>
import { computed } from 'vue'

/*
 | The "Repeat enquiry" sub-stage label, drawn beside a StageBadge. Not a
 | stage: the lead keeps its real one, and this says only that the customer
 | enquired again and nobody has moved the lead on since.
 |
 | `info` is the lead's `repeat_enquiry` — { source, enquired_at, times } — and
 | null renders nothing, so a page can place it unconditionally.
 */
const props = defineProps({
  info: { type: Object, default: null },
})

const tooltip = computed(() => {
  if (!props.info) return ''

  const date = new Date(props.info.enquired_at).toLocaleDateString('en-IN',
    { day: 'numeric', month: 'short', year: 'numeric' })

  return `Enquired again via ${props.info.source} on ${date}`
    + (props.info.times > 1 ? ` · ${props.info.times} times` : '')
})
</script>

<template>
  <span v-if="info" :title="tooltip"
        class="inline-flex items-center whitespace-nowrap rounded-full bg-violet-50 px-2 py-0.5
               text-[11px] font-semibold text-violet-700 ring-1 ring-violet-200">
    Repeat enquiry
  </span>
</template>
