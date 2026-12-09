<script setup>
/*
 | The leads report: one page, shared groupings.
 |
 | Every "Leads · By …" link in the sidebar lands here with a different `group`
 | in the query string. The server sends rows of the same shape for each
 | dimension. Channel partners get no chart and only the partners with leads
 | in the period; every number opens the leads it counts — see cellHref().
 |
 | Two populations are on screen at once and the notes say so, because they are
 | measured over the same window through different columns:
 |
 |   Leads          leads.created_at in the range — who arrived
 |   Site visits
 |   Bookings       todos.outcome_stage with todos.completed_at in the range,
 |   Lost           counted once per lead — what happened
 |
 | A booking is counted on the day it happened, so a lead that came in months
 | ago and booked this week is in the Bookings column and not in the Leads one.
 | That is the whole reason the two are not the same query.
 */
import { computed } from 'vue'

import AppLayout from '@/Layouts/AppLayout.vue'
import ReportFilterBar from '@/Components/ReportFilterBar.vue'
import ReportKpis from '@/Components/ReportKpis.vue'
import ReportChart from '@/Components/ReportChart.vue'
import ReportTable from '@/Components/ReportTable.vue'
import { useReportFilters } from '@/composables/useReportFilters.js'
import { withoutEmpty } from '@/lib/withoutEmpty.js'

const props = defineProps({
  rows: Array,
  totals: Object,
  filters: Object,
  range: Object,
  options: Object,
  // per column, what its numbers open on the Leads page — see drillLinks()
  links: Object,
  // the rows overlap: a lead is in every row it chose — see multiLeadRows()
  multi: { type: Boolean, default: false },
})

/*
 | `group` is the only key this page owns besides the dates, and it rides along
 | with every range change — see useReportFilters. Note the getter: the props
 | object is reactive, so reading `props.filters` inside the closure is what
 | keeps the grouping current after an Inertia visit reuses this component.
 */
const { selectRange, set, clear } = useReportFilters(route('reports.leads'), () => props.filters, ['group', 'project'])

// By project ignores the project filter, so it does not offer it either
const byProject = computed(() => props.filters.group === 'project')
const byPartner = computed(() => props.filters.group === 'channel_partner')
// By stage counts leads whose current stage was set in the period, not created in it
const byStage = computed(() => props.filters.group === 'stage')
// stages and sources keep the Stages & Sources page's order: no re-sorting
const settingsOrder = computed(() => ['stage', 'source'].includes(props.filters.group))
const selectProject = event => set({ project: event.target.value })

// only "No channel partner" (or nothing) left: no broker brought a lead
const noPartnerLeads = computed(() => byPartner.value && !props.rows.some(row => row.key !== '__none__'))

const dimension = computed(() => props.options.dimensions[props.filters.group] ?? 'Group')

/*
 | The drill-through: every number opens exactly the leads it counts.
 |
 | The server sends both halves, so the link cannot be built from a guess about
 | what a column means: `links[column]` is the window, the project filter and
 | the date basis that makes the Leads page list that column's population —
 | created (or stage set, on By stage) for Leads, reached site visit / booking /
 | marked lost for the other three, through the same query the report counts
 | with — and `row.drill` is the Leads page filter naming the row's group, or
 | null when there is none to give (Unassigned, No channel partner, the
 | multi-choice rows).
 |
 | `from`/`to` rather than the range word, so the list is filtered by the exact
 | window the report measured whichever preset produced it. reset=1 makes the
 | link the whole instruction, so nothing left in that page's session narrows
 | the list further than the number that was clicked. A 0 opens nothing.
 */
const LINKED = ['total', 'visits', 'booked', 'lost']

const cellHref = (row, column) => {
  if (!LINKED.includes(column) || !row.drill || !row[column]) return null

  return route('leads.index', withoutEmpty({ reset: 1, ...props.links[column], ...row.drill }))
}

// the totals row: the same links, without a group filter
const totalHref = column => LINKED.includes(column) && props.totals[column]
  ? route('leads.index', withoutEmpty({ reset: 1, ...props.links[column] }))
  : null

// the whole row opens what its Leads number counts — nothing, when that is 0
const href = row => cellHref(row, 'total')

const leadsMeaning = computed(() => byStage.value
  ? 'Leads whose stage was updated in the period'
  : 'Created in the selected period')

// what "Leads" counts in this grouping, in plain words, under the tiles
const leadsNote = computed(() => byStage.value
  ? 'Leads: leads whose stage was updated in the period, shown under the stage they are in now. A new lead counts on the day it was added, in its first stage.'
  : `Leads: leads created in the period, grouped by ${dimension.value.toLowerCase()}.`)

const kpis = computed(() => [
  { v: props.totals.total, l: 'Leads', d: leadsMeaning.value },
  { v: props.totals.visits, l: 'Site visits', d: 'Visited in the selected period' },
  { v: props.totals.booked, l: 'Bookings', tone: 'good', d: 'Booked in the selected period' },
  { v: props.totals.lost, l: 'Lost', tone: 'bad', d: 'Closed without booking in the period' },
])

const columns = computed(() => [
  { key: 'label', label: dimension.value, type: 'text' },
  { key: 'total', label: 'Leads', type: 'number', note: leadsMeaning.value },
  { key: 'share', label: '% of leads', type: 'percent', note: byStage.value ? "This stage's share of the leads whose stage was updated" : "This group's share of the leads created" },
  { key: 'visits', label: 'Site visits', type: 'number', note: 'Visited in the period, counted once per lead' },
  { key: 'booked', label: 'Bookings', type: 'number', note: 'Booked in the period, counted once per lead' },
  { key: 'lost', label: 'Lost', type: 'number', note: 'Closed without booking in the period' },
])
</script>

<template>

  <AppLayout title="Leads report" :subtitle="`Grouped by ${dimension.toLowerCase()} · ${range.label}`">
    <ReportFilterBar :range="range" :presets="options.ranges"
                     @select="selectRange" @clear="clear">
      <label v-if="!byProject" class="flex w-full items-center gap-2 md:w-auto">
        <span class="text-xs font-semibold text-slate-500">Project</span>
        <select :value="String(filters.project ?? '')" aria-label="Project" class="!w-full md:!w-auto !py-1.5 text-sm"
                @change="selectProject">
          <option value="">All projects</option>
          <option v-for="p in options.projects" :key="p.id" :value="String(p.id)">{{ p.name }}</option>
        </select>
      </label>
    </ReportFilterBar>

    <ReportKpis :kpis="kpis" />
    <p class="-mt-3 mb-5 text-xs leading-relaxed text-slate-500">{{ leadsNote }}</p>

    <div v-if="!byPartner" class="mb-5">
      <ReportChart :rows="rows" :title="`Leads by ${dimension.toLowerCase()}`"
                   metric="Leads" :bar-only="multi"
                   :colors="filters.group === 'stage' ? options.stageColors : null"
                   :note="`${byStage ? 'Leads whose stage was updated' : 'Leads created'} ${range.label}, zero-filled so an empty ${dimension.toLowerCase()} still shows.`" />
    </div>

    <!--
      The same breakdown as numbers. Sortable on every column, and every
      number is a link to the leads it counts: Broker's Bookings opens the
      broker leads booked in this window, Broker's Leads (or the row) the
      broker leads created in it.
    -->
    <p v-if="multi" class="mb-3 text-xs leading-relaxed text-slate-500">
      A lead with more than one choice is counted in each row it chose, so rows can add up to more than the total.
    </p>
    <!-- no sort key leaves these rows in the order sent, which is config order -->
    <p v-if="noPartnerLeads" class="card mb-3 p-6 text-center text-sm text-slate-500" role="status">
      No channel partner brought leads in this period.
    </p>
    <!--
      channel partners arrive ordered, with "No channel partner" last; stages
      and sources arrive in the settings order and cannot be re-sorted
    -->
    <ReportTable v-if="rows.length" :rows="rows" :columns="columns" :href="href"
                 :cell-href="cellHref" :total-href="totalHref"
                 :sort="multi || byPartner || settingsOrder ? '' : 'total'"
                 :sortable="!settingsOrder"
                 :totals="multi ? totals : null" />

    <p class="mt-3 text-xs leading-relaxed text-slate-400">
      Site visits, bookings and lost count what happened between these dates, once per lead,
      from the follow-up history<template v-if="byStage">.</template><template v-else> — so a lead that arrived earlier and booked this week is in
      Bookings without being in Leads.</template><template v-if="!multi"> Click any number to open the leads it counts.</template>
    </p>
  </AppLayout>
</template>
