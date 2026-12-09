<script setup>
/*
 | The breakdown as numbers, sortable on every column, and the drill-through.
 |
 | The drill-through is what separates this from a picture of a chart: a row is
 | a count over a population, and clicking it opens the list that population
 | actually is. The parent builds the link, because only the parent knows which
 | page a row belongs on and which filter names that group there — this file
 | only knows that a row either has somewhere to go or does not.
 |
 | A row with no href is one with nowhere to go — the Unassigned bucket, say. The Leads page's
 | assigned-to filter takes a user id and there is no id to give it, so the row
 | is rendered plainly rather than as a link that would quietly land on an
 | unfiltered list.
 */
import { ref, computed } from 'vue'
import { Link } from '@inertiajs/vue3'

const props = defineProps({
  rows: { type: Array, required: true },
  /*
   | [{ key, label, type, note? }] — type is 'text' | 'number' | 'percent' |
   | 'days' and decides both the alignment and how a null prints.
   */
  columns: { type: Array, required: true },
  // (row) => href, or null for a row with nowhere to go
  href: { type: Function, default: () => null },
  /*
   | (row, columnKey) => href or null: a number cell that opens the records it
   | counts, which need not be the row's own — see Reports/Leads.vue. Null
   | leaves the cell as plain text.
   */
  cellHref: { type: Function, default: () => null },
  // (columnKey) => href or null, the same for the footer's figures
  totalHref: { type: Function, default: () => null },
  sort: { type: String, default: 'total' },
  /*
   | The footer's figures, keyed like a row, for a report whose rows overlap and
   | cannot be summed. Without it the footer sums the rows, as it always has.
   */
  totals: { type: Object, default: null },
  /*
   | false: the rows stay in the order sent and the headers are plain labels —
   | no arrows, nothing to click. For groupings whose order is a setting.
   */
  sortable: { type: Boolean, default: true },
})

const key = ref(props.sort)
const dir = ref('desc')

const toggle = column => {
  if (key.value === column.key) {
    dir.value = dir.value === 'asc' ? 'desc' : 'asc'
    return
  }

  key.value = column.key
  // a name reads naturally from A, a measurement from its largest value
  dir.value = column.type === 'text' ? 'asc' : 'desc'
}

/*
 | Nulls sort last in both directions, always.
 |
 | A null here is "nothing to divide by" — a group with no leads has no
 | conversion — and it is not a small number. Sorted as one it would take the
 | whole top of an ascending sort by conversion, which is the one column
 | somebody sorts to find their worst channel, and bury the real answer
 | underneath a run of em dashes.
 */
const sorted = computed(() => {
  if (!props.sortable) return props.rows

  const rows = [...props.rows]
  const sign = dir.value === 'asc' ? 1 : -1

  return rows.sort((a, b) => {
    const x = a[key.value]
    const y = b[key.value]

    if (x === null || x === undefined) return y === null || y === undefined ? 0 : 1
    if (y === null || y === undefined) return -1

    return typeof x === 'string' ? sign * x.localeCompare(y) : sign * (x - y)
  })
})

const fmt = (row, column) => {
  const v = row[column.key]

  if (v === null || v === undefined) return '—'

  return column.type === 'percent' ? `${v}%`
    : column.type === 'days' ? `${v} d`
    : v
}

const numeric = column => column.type !== 'text'

const totalOf = column => {
  if (props.totals) return column.key in props.totals ? fmt(props.totals, column) : null

  if (column.type !== 'number') return null

  return props.rows.reduce((sum, r) => sum + (r[column.key] ?? 0), 0)
}
</script>

<template>
  <div class="card overflow-hidden">
    <!-- desktop -->
    <div class="hidden overflow-x-auto lg:block">
    <table class="w-full text-sm">
      <thead>
        <tr class="bg-slate-50 text-left text-xs text-slate-500">
          <th v-for="c in columns" :key="c.key"
              class="px-4 py-2.5 font-semibold"
              :class="numeric(c) ? 'text-right' : 'text-left'"
              :aria-sort="!sortable ? undefined : key === c.key ? (dir === 'asc' ? 'ascending' : 'descending') : 'none'">
            <span v-if="!sortable" :title="c.note || undefined">{{ c.label }}</span>
            <button v-else class="inline-flex items-center gap-1 hover:text-slate-800"
                    :title="c.note || `Sort by ${c.label}`"
                    @click="toggle(c)">
              {{ c.label }}
              <span class="text-[10px]" :class="key === c.key ? 'text-teal-700' : 'text-slate-300'">
                {{ key === c.key && dir === 'asc' ? '▲' : '▼' }}
              </span>
            </button>
          </th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="row in sorted" :key="row.key"
            class="border-t border-slate-100"
            :class="href(row) ? 'cursor-pointer hover:bg-teal-50/60' : ''"
            @click="href(row) && $inertia.visit(href(row))">
          <td v-for="c in columns" :key="c.key"
              class="px-4 py-3"
              :class="[numeric(c) ? 'text-right tabular-nums' : 'font-medium',
                       c.key === 'total' ? 'font-semibold' : '']">
            <!--
              The link lives in the name cell rather than around the row: a <tr>
              cannot be an anchor, and a row that only responds to a click is a
              row nobody can reach with a keyboard or open in a new tab.
            -->
            <Link v-if="c.key === 'label' && href(row)" :href="href(row)"
                  class="text-teal-800 underline-offset-2 hover:underline"
                  @click.stop>{{ row.label }}</Link>
            <Link v-else-if="cellHref(row, c.key)" :href="cellHref(row, c.key)"
                  class="text-teal-800 underline underline-offset-2 decoration-teal-800/30 hover:decoration-teal-800"
                  :title="c.note ? `Open these leads: ${c.note.toLowerCase()}` : undefined"
                  @click.stop>{{ fmt(row, c) }}</Link>
            <span v-else :class="c.key === 'label' && !href(row) ? 'text-slate-500' : ''">
              {{ fmt(row, c) }}
            </span>
          </td>
        </tr>
      </tbody>
      <!--
        Summed from the rows on screen, never counted again. The rows are
        zero-filled across every group and each lead falls in exactly one of
        them, so this is the same population the summary cards above count — a
        footer that disagreed with them would be the one failure a report
        cannot survive.
      -->
      <tfoot>
        <tr class="border-t-2 border-slate-200 bg-slate-50 text-xs font-semibold text-slate-600">
          <td v-for="c in columns" :key="c.key" class="px-4 py-2.5"
              :class="numeric(c) ? 'text-right tabular-nums' : ''">
            <Link v-if="c.key !== 'label' && totalHref(c.key)" :href="totalHref(c.key)"
                  class="text-teal-800 underline underline-offset-2 decoration-teal-800/30 hover:decoration-teal-800">
              {{ totalOf(c) }}
            </Link>
            <template v-else>{{ c.key === 'label' ? 'Total' : (totalOf(c) ?? '') }}</template>
          </td>
        </tr>
      </tfoot>
    </table>
    </div>

    <!-- mobile: the same rows as cards, the same order the sort put them in -->
    <div class="divide-y divide-slate-100 lg:hidden">
      <div v-if="sortable" class="flex flex-wrap gap-x-3 gap-y-1 bg-slate-50 px-4 py-2.5 text-xs text-slate-500">
        <span class="font-semibold">Sort by</span>
        <button v-for="c in columns" :key="c.key"
                class="font-medium" :class="key === c.key ? 'text-teal-700' : 'hover:text-slate-700'"
                @click="toggle(c)">
          {{ c.label }}{{ key === c.key ? (dir === 'asc' ? ' ▲' : ' ▼') : '' }}
        </button>
      </div>

      <!--
        A card is not one link any more: each number opens its own leads, and
        links cannot nest. The name opens what the row does on desktop.
      -->
      <div v-for="row in sorted" :key="row.key" class="px-4 py-3">
        <div class="flex items-baseline justify-between gap-3">
          <Link v-if="href(row)" :href="href(row)" class="font-semibold text-teal-800">{{ row.label }}</Link>
          <span v-else class="font-semibold text-slate-600">{{ row.label }}</span>
          <Link v-if="cellHref(row, 'total')" :href="cellHref(row, 'total')"
                class="text-lg font-bold tabular-nums text-teal-800 underline underline-offset-2 decoration-teal-800/30">{{ row.total }}</Link>
          <span v-else class="text-lg font-bold tabular-nums">{{ row.total }}</span>
        </div>
        <dl class="mt-1 flex flex-wrap gap-x-4 gap-y-0.5 text-xs text-slate-500">
          <div v-for="c in columns.filter(c => c.key !== 'label' && c.key !== 'total')"
               :key="c.key" class="flex gap-1">
            <dt>{{ c.label }}</dt>
            <dd class="font-medium tabular-nums text-slate-700">
              <Link v-if="cellHref(row, c.key)" :href="cellHref(row, c.key)"
                    class="text-teal-800 underline underline-offset-2 decoration-teal-800/30">{{ fmt(row, c) }}</Link>
              <template v-else>{{ fmt(row, c) }}</template>
            </dd>
          </div>
        </dl>
      </div>
    </div>
  </div>
</template>
