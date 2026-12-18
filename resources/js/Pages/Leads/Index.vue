<script setup>
import { reactive, computed, ref } from 'vue'
import { Link, router, usePage } from '@inertiajs/vue3'
import AppLayout from '@/Layouts/AppLayout.vue'
import MissingContactBadge from '@/Components/MissingContactBadge.vue'
import StageBadge from '@/Components/StageBadge.vue'
import RepeatEnquiryBadge from '@/Components/RepeatEnquiryBadge.vue'
import LeadFormModal from '@/Components/LeadFormModal.vue'
import LeadViewModal from '@/Components/LeadViewModal.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import AssignedTo from '@/Components/AssignedTo.vue'
import FilterChips from '@/Components/FilterChips.vue'
import BulkWhatsAppModal from '@/Components/BulkWhatsAppModal.vue'
import { useFilterVisit, useDebouncedFilters } from '@/composables/useFilterVisit.js'
import { brokerLabel } from '@/lib/brokerLabel.js'
import { filterable } from '@/composables/useTaxonomy'

const props = defineProps({
  leads: Object,
  filters: Object,
  options: Object,
  // the stage breakdown of this list, every filter applied except stage
  stageCounts: Object,
  // leads with an open repeat enquiry, under the same filters as the chips
  repeatCount: { type: Number, default: 0 },
  // the tags a bulk WhatsApp send can pick from; empty for anyone not admin
  whatsappTags: { type: Array, default: () => [] },
})

// every source there has ever been, retired ones marked — see filterable()
const sourceFilterOptions = computed(() => filterable(props.options.sources, props.options.activeSources))

const role = computed(() => usePage().props.auth.user.role)
const canEdit = computed(() => role.value !== 'telecaller')
// server-resolved, not a role check — see LeadController::options(): a
// telecaller granted `add_leads` gets the button, same as everywhere else
// this permission is read
const canAdd = computed(() => props.options.can.add)
const isAdmin = computed(() => role.value === 'admin')

/* ---------------- filters, kept in the session ---------------- */

const f = reactive({
  search: props.filters.search ?? '',
  // set by the chips now, not by a dropdown
  stage: props.filters.stage ?? '',
  // the "Repeat enquiry" chip: '1' or ''
  repeat: props.filters.repeat ?? '',
  project_id: props.filters.project_id ?? '',
  source: props.filters.source ?? '',
  // where the leads report's "By channel partner" rows drill through to
  channel_partner_id: props.filters.channel_partner_id ?? '',
  assigned_to: props.filters.assigned_to ?? '',
  /*
   | The two Lost-only filters. '' is Created — the dates mean what they mean
   | everywhere else — and 'lost' moves them onto the loss. Both are cleared
   | the moment the stage leaves Lost, here and again on the server, so a
   | filter nobody can see never narrows the list.
   */
  date_basis: props.filters.date_basis ?? '',
  reason: props.filters.reason ?? '',

  // '' is All time. 'custom' is a state of this control only — the server
  // stores the pair of dates and derives the word on the way back out
  range: props.filters.range ?? '',
  from: props.filters.from ?? '',
  to: props.filters.to ?? '',
})

const { visit } = useFilterVisit(route('leads.index'))

/*
 | A preset and a custom pair are alternatives, so only one of them is ever on
 | the wire. Without this, switching from a custom range back to "Last 7 days"
 | would still carry the two dates along, and the server — which reads a pair as
 | custom whatever else it is told — would keep showing the custom range under a
 | control that said something else.
 |
 | 'custom' itself is never sent. It is not a value the server stores; the dates
 | are, and it infers the word from them.
 */
const payload = () => {
  const custom = f.range === 'custom'

  return { ...f, range: custom ? '' : f.range, from: custom ? f.from : '', to: custom ? f.to : '' }
}

/*
 | The same rules the server applies, so an impossible range is never sent.
 |
 | Both dates are ISO yyyy-mm-dd, so they compare correctly as plain strings and
 | none of this has to build a Date. That matters: the browser may be in any
 | timezone, and `options.today` is today in IST as the server sees it.
 */
const dateError = computed(() => {
  if (f.range !== 'custom' || !f.from || !f.to) return ''
  if (f.from > f.to) return 'From must not be after To.'
  if (f.to > props.options.today) return 'To must not be in the future.'
  return ''
})

/*
 | Every field the page owns goes out on every visit, and reset=1 goes with
 | them, so the request is the whole instruction: what is named is on, what is
 | missing is off. The empty ones are dropped before it leaves — see
 | withoutEmpty() in the composable for why the two belong together.
 |
 | A half-typed custom range sends nothing at all. The error is already on
 | screen; a visit on top of it would either reload the same list for no reason
 | or apply a range the user has not finished choosing.
 */
const push = () => {
  if (f.range === 'custom' && (!f.from || !f.to || dateError.value)) return

  visit({ reset: 1, ...payload() })
}

const filters = useDebouncedFilters(f, push)

const clearFilters = () => {
  filters.silently(() => Object.keys(f).forEach(k => (f[k] = '')))
  filters.cancel()

  // every field is empty now, so this sends reset=1 and nothing else: the
  // session entry is wiped and nothing survives to reappear on the next visit.
  // That is the stage chip back to All and the dates back to All time too.
  push()
}

/* ---------------- stage chips ---------------- */

/*
 | All, then one per configured stage, in config order.
 |
 | The counts are the server's — one grouped query over this same filtered list
 | with the stage clause left out — so clicking a chip re-filters the table
 | without moving the numbers on the chips beside it. "All" is summed from the
 | others on that side, so the row can never fail to add up.
 |
 | Colours come from config through options.stageColors, the same map StageBadge
 | reads, so a chip and a badge for one stage are the same colour. All has none:
 | it is not a stage, and it is styled from the palette's slate instead.
 */
/*
 | After the stages, "Repeat enquiry": leads with an open repeat enquiry, at any
 | stage — the sub-stage label as a filter. It is one of the row's choices, so
 | picking it lets go of a stage and picking a stage lets go of it. Violet, the
 | label's own colour. Its count is not part of All, which is summed from the
 | stages.
 */
const REPEAT = '__repeat'

const chips = computed(() => [
  { key: '', label: 'All', value: props.stageCounts.total, color: null },
  ...props.stageCounts.bars.map(bar => ({ ...bar, color: props.options.stageColors[bar.key] })),
  { key: REPEAT, label: 'Repeat enquiry', value: props.repeatCount, color: '#7C3AED' },
])

const activeChip = computed(() => f.repeat ? REPEAT : f.stage)

/** Clicking the active chip clears the filter, exactly as All does. */
const setStage = key => {
  if (key === REPEAT) {
    filters.silently(() => {
      f.repeat = f.repeat ? '' : '1'
      f.stage = ''
      // the Lost-only filters go with the stage, as they do below
      f.date_basis = ['stage', 'activity'].includes(f.date_basis) ? f.date_basis : ''
      f.reason = ''
    })
    filters.cancel()
    push()

    return
  }

  filters.silently(() => {
    f.repeat = ''
    f.stage = f.stage === key ? '' : key
    // Marked lost is where Lost starts; Stage updated and a report's activity
    // basis stay put; anything else goes back to Created
    f.date_basis = f.stage === 'lost' ? 'lost' : (['stage', 'activity'].includes(f.date_basis) ? f.date_basis : '')
    if (f.stage !== 'lost') f.reason = ''
  })
  filters.cancel()
  push()
}

/* ---------------- modals ---------------- */
const formOpen = ref(false)
const editing = ref(null)
const viewOpen = ref(false)
const viewId = ref(null)
const confirmOpen = ref(false)
const deleting = ref(null)
const processing = ref(false)

const openAdd = () => { editing.value = null; formOpen.value = true }
const openEdit = lead => { editing.value = lead; formOpen.value = true }
const openView = id => { viewId.value = id; viewOpen.value = true }

const editFromView = id => {
  viewOpen.value = false
  editing.value = props.leads.data.find(l => l.id === id)
  formOpen.value = true
}

const confirmDelete = lead => { deleting.value = lead; confirmOpen.value = true }

const doDelete = () => {
  processing.value = true
  router.delete(route('leads.destroy', deleting.value.id), {
    preserveScroll: true,
    onFinish: () => { processing.value = false; confirmOpen.value = false },
  })
}

/* ---------------- bulk WhatsApp, admin only ---------------- */

/*
 | Ticked on this page, or everything the filter matches. Either way the
 | server works out who will actually receive it before anything is sent.
 */
const canBulk = computed(() => isAdmin.value && props.whatsappTags.length > 0)
const ticked = ref([])
const allTicked = computed(() => props.leads.data.length > 0
  && props.leads.data.every(l => ticked.value.includes(l.id)))
const toggleAll = () => {
  ticked.value = allTicked.value ? [] : props.leads.data.map(l => l.id)
}

const bulkOpen = ref(false)
const bulkMode = ref('selected')
const openBulk = mode => { bulkMode.value = mode; bulkOpen.value = true }

/* ---------------- helpers ---------------- */
const fmtDate = v => v ? new Date(v).toLocaleDateString('en-IN',
  { day: '2-digit', month: 'short', year: '2-digit' }) : '—'

const ageClass = d => d === null ? 'text-slate-400'
  : d > 7 ? 'text-rose-700' : d > 3 ? 'text-amber-700' : 'text-slate-600'

// the Name cell's requirements line: "3 BHK, 3.5 BHK · Floors 3, 4, Penthouse".
// Numbered floors show as their key; any other floor (Penthouse) by its label,
// and on its own without the "Floor" prefix.
const requirementsLine = (l, maxTypes = 3, maxFloors = 5) => {
  const list = (items, max) => items.slice(0, max).join(', ')
    + (items.length > max ? ` +${items.length - max} more` : '')
  const types = (l.residence_types ?? []).map(k => props.options.residenceTypes[k] ?? k)
  const floorKeys = l.preferred_floors ?? []
  const isNumbered = k => /^\d+$/.test(k)
  const floors = floorKeys.map(k => isNumbered(k) ? k : (props.options.floors[k] ?? k))
  const prefix = !floorKeys.some(isNumbered) ? '' : floorKeys.length > 1 ? 'Floors ' : 'Floor '

  return [
    list(types, maxTypes),
    floors.length ? `${prefix}${list(floors, maxFloors)}` : '',
  ].filter(Boolean).join(' · ')
}
</script>

<template>

  <AppLayout title="Leads" subtitle="All enquiries across projects">
    <template #actions>
      <button v-if="canAdd" class="btn w-full sm:w-auto" @click="openAdd">Add lead</button>
    </template>

    <div class="card overflow-hidden">

      <!--
        Filters. Everything is full width and stacked below md, and inline from
        768 up — six controls do not fit on one line until about 1100px, so
        above md they wrap onto a second row rather than being squeezed to
        widths nobody can read a project name in.

        No stage dropdown: the chips below are the stage filter now, and having
        both would be two controls for one piece of state.
      -->
      <div class="flex flex-wrap gap-2 border-b border-slate-100 p-3 sm:p-4">
        <input v-model="f.search" type="search" placeholder="Search name, mobile or email"
               class="w-full md:!w-64" />
        <select v-model="f.project_id" class="w-full md:!w-44">
          <option value="">All projects</option>
          <option v-for="p in options.projects" :key="p.id" :value="p.id">{{ p.name }}</option>
        </select>
        <!--
          Every source there has ever been, retired ones marked. A filter reads
          rather than writes — see filterable() — so narrowing to a source the
          admin switched off last month still finds the leads that came through
          it, which is exactly when somebody wants to.
        -->
        <select v-model="f.source" class="w-full md:!w-40">
          <option value="">All sources</option>
          <option v-for="o in sourceFilterOptions" :key="o.key" :value="o.key">{{ o.label }}</option>
        </select>

        <!--
          The channel partner. This is the control the leads report's
          "By channel partner" rows drill through to — a row there is a count
          over a population, and clicking it has to open that population as a
          list. Without a control here the filter would arrive from the report,
          apply, and be invisible and unclearable on the page it landed on.
        -->
        <select v-model="f.channel_partner_id" class="w-full md:!w-52"
                aria-label="Channel partner">
          <option value="">All channel partners</option>
          <option v-for="p in options.channelPartners" :key="p.id" :value="p.id">{{ p.label }}</option>
        </select>
        <select v-if="isAdmin" v-model="f.assigned_to" class="w-full md:!w-44"
                aria-label="Assigned to">
          <option value="">Assigned to</option>
          <option v-for="u in options.users" :key="u.id" :value="u.id">
            {{ u.first_name }} {{ u.last_name }}
          </option>
        </select>

        <!-- on leads.created_at; the server owns the boundaries -->
        <select v-model="f.range" class="w-full md:!w-36" aria-label="Date added">
          <option value="">All time</option>
          <option value="today">Today</option>
          <option value="7">Last 7 days</option>
          <option value="30">Last 30 days</option>
          <option value="custom">Custom…</option>
        </select>

        <!--
          Only when it is asked for, and nothing is applied until both dates are
          set and agree with each other. `max` is today in IST from the server,
          not the browser's idea of today.
        -->
        <template v-if="f.range === 'custom'">
          <input v-model="f.from" type="date" :max="options.today"
                 class="w-full md:!w-40" aria-label="From date" />
          <input v-model="f.to" type="date" :min="f.from" :max="options.today"
                 class="w-full md:!w-40" aria-label="To date" />
        </template>

        <!--
          Which column the dates read is a choice the user can see, never one
          made behind their back — a date field that silently changed meaning
          with the stage is how a number gets misread. Stage updated is offered
          whenever there are dates (the leads report's By stage rows drill
          through to it); Marked lost only while the stage is Lost. The
          activity basis is where the report's other rows drill through to,
          and is only offered while it is on — Created switches it back off.
        -->
        <fieldset v-if="f.stage === 'lost' || f.range !== '' || f.date_basis === 'stage' || f.date_basis === 'activity'"
                  class="flex w-full items-center gap-3 rounded-md border border-slate-200 px-3 py-1.5 text-sm md:w-auto">
          <legend class="sr-only">Dates apply to</legend>
          <span class="text-xs font-semibold text-slate-500" aria-hidden="true">Dates apply to</span>
          <label class="flex items-center gap-1.5">
            <input v-model="f.date_basis" type="radio" value="" /> Created
          </label>
          <label class="flex items-center gap-1.5">
            <input v-model="f.date_basis" type="radio" value="stage" /> Stage updated
          </label>
          <label v-if="f.stage === 'lost'" class="flex items-center gap-1.5">
            <input v-model="f.date_basis" type="radio" value="lost" /> Marked lost
          </label>
          <label v-if="f.date_basis === 'activity'" class="flex items-center gap-1.5">
            <input v-model="f.date_basis" type="radio" value="activity" /> Created or had a visit, booking or loss in the period
          </label>
        </fieldset>
        <template v-if="f.stage === 'lost'">
          <select v-model="f.reason" class="w-full md:!w-48" aria-label="Reason for loss">
            <option value="">All reasons</option>
            <option v-for="(label, key) in options.lossReasons" :key="key" :value="key">{{ label }}</option>
          </select>
        </template>

        <button class="btn-ghost w-full md:w-auto" @click="clearFilters">Clear</button>

        <!-- w-full so the complaint gets a line of its own rather than
             elbowing a control off the row it belongs to -->
        <p v-if="dateError" class="w-full text-xs font-medium text-rose-700" role="alert">
          {{ dateError }}
        </p>
      </div>

      <!--
        Stage chips: the stage filter, and the stage breakdown, in one control.
        The strip itself is FilterChips, shared with the To-do page so the two
        cannot drift apart.
      -->
      <FilterChips :chips="chips" :active="activeChip" @select="setStage" />

      <div v-if="canBulk && leads.total" class="flex flex-wrap items-center gap-2 border-b border-slate-100 px-3 py-2 sm:px-4">
        <span class="text-xs text-slate-500">WhatsApp a tag to</span>
        <button class="btn-xs" :disabled="!ticked.length" @click="openBulk('selected')">
          {{ ticked.length ? `the ${ticked.length} ticked` : 'ticked leads (tick some below)' }}
        </button>
        <button class="btn-xs" @click="openBulk('filter')">all {{ leads.total }} matching</button>
      </div>

      <!-- empty -->
      <div v-if="!leads.data.length" class="px-5 py-14 text-center text-sm text-slate-500">
        <p class="mb-1 font-semibold text-slate-700">No leads match these filters</p>
        Clear the filters, or add the first lead for this project.
      </div>

      <!--
        desktop table, only from the width where every column and the actions
        fit beside the sidebar; overflow-x-auto is the net under that, and the
        actions column is sticky so it stays reachable if the net is ever used
      -->
      <div v-else class="hidden overflow-x-auto min-[1366px]:block">
      <table class="w-full text-sm">
        <thead>
          <tr class="bg-slate-50 text-left text-xs text-slate-500">
            <th v-if="canBulk" class="w-8 py-2.5 pl-3">
              <input type="checkbox" class="h-4 w-4" :checked="allTicked" aria-label="Tick every lead on this page"
                     @change="toggleAll" />
            </th>
            <th class="min-w-36 px-2 py-2.5 font-semibold">Name</th>
            <th class="px-2 py-2.5 font-semibold">Mobile</th>
            <th class="px-2 py-2.5 font-semibold">Stage</th>
            <th class="min-w-24 px-2 py-2.5 font-semibold">Project</th>
            <th class="min-w-24 px-2 py-2.5 font-semibold">Source</th>
            <th v-if="isAdmin" class="min-w-35 px-2 py-2.5 font-semibold">Assigned to</th>
            <th class="px-2 py-2.5 font-semibold">Created</th>
            <th class="min-w-14 px-2 py-2.5 text-[11px] font-semibold leading-tight">Days in stage</th>
            <th class="sticky right-0 bg-slate-50 px-2 py-2.5"></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="l in leads.data" :key="l.id"
              class="group border-b border-l-4 border-slate-100 hover:bg-slate-50/70"
              :style="{ borderLeftColor: options.stageColors[l.stage] }">
            <td v-if="canBulk" class="py-3 pl-3">
              <input v-model="ticked" type="checkbox" :value="l.id" class="h-4 w-4" :aria-label="`Tick ${l.full_name}`" />
            </td>
            <td class="px-2 py-3">
              <div class="wrap-anywhere font-semibold">{{ l.full_name }}</div>
              <div class="wrap-anywhere text-xs text-slate-400">{{ l.email }}</div>
              <!-- w-0 min-w-full: fills the column without ever widening it -->
              <div v-if="requirementsLine(l)" class="w-0 min-w-full truncate text-xs text-slate-400"
                   :title="requirementsLine(l, Infinity, Infinity)">{{ requirementsLine(l) }}</div>
            </td>
            <td class="whitespace-nowrap px-2 py-3">{{ l.mobile_number }}<MissingContactBadge :lead="l" class="!whitespace-normal" />
              <div v-if="l.alternate_mobile_number" class="text-xs text-slate-400">{{ l.alternate_mobile_number }}</div></td>
            <td class="px-2 py-3">
              <div class="flex flex-col items-start gap-1"><StageBadge :stage="l.stage" /><RepeatEnquiryBadge :info="l.repeat_enquiry" /></div>
            </td>
            <td class="px-2 py-3">{{ l.project?.name }}</td>
            <td class="px-2 py-3">
              {{ options.sources[l.source] }}
              <!-- the partner this lead came through, or the free text a lead
                   from before the partner list still carries -->
              <div v-if="brokerLabel(l)" class="text-xs text-slate-400">{{ brokerLabel(l) }}</div>
            </td>
            <td v-if="isAdmin" class="wrap-anywhere px-2 py-3"><AssignedTo :user="l.owner" /></td>
            <td class="whitespace-nowrap px-2 py-3">{{ fmtDate(l.created_at) }}</td>
            <td class="px-2 py-3 font-semibold" :class="ageClass(l.days_in_stage)">
              {{ l.days_in_stage === null ? '—' : l.days_in_stage + 'd' }}
            </td>
            <td class="sticky right-0 bg-white px-2 py-3 group-hover:bg-slate-50">
              <div class="flex gap-1">
                <button class="btn-xs min-h-8 whitespace-nowrap px-1.5" @click="openView(l.id)">View</button>
                <button v-if="canEdit" class="btn-xs min-h-8 whitespace-nowrap px-1.5" @click="openEdit(l)">Edit</button>
                <button v-if="isAdmin" class="btn-xs min-h-8 whitespace-nowrap px-1.5 hover:!border-rose-600 hover:!text-rose-700"
                        @click="confirmDelete(l)">Delete</button>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
      </div>

      <!-- mobile cards: a nine column table is unusable on a phone -->
      <div v-if="leads.data.length" class="divide-y divide-slate-100 min-[1366px]:hidden">
        <div v-for="l in leads.data" :key="l.id" class="border-l-4 p-4"
             :style="{ borderLeftColor: options.stageColors[l.stage] }">
          <div class="mb-2 flex items-start justify-between gap-3">
            <input v-if="canBulk" v-model="ticked" type="checkbox" :value="l.id" class="mt-1 h-4 w-4 flex-none"
                   :aria-label="`Tick ${l.full_name}`" />
            <div class="flex min-w-0 flex-1 flex-col items-start gap-2 sm:flex-row sm:justify-between sm:gap-3">
              <div class="w-full min-w-0 sm:flex-1">
                <div class="break-words font-semibold">{{ l.full_name }}</div>
                <div class="text-xs text-slate-400">{{ l.mobile_number }}</div>
                <div v-if="l.alternate_mobile_number" class="text-xs text-slate-400">{{ l.alternate_mobile_number }}</div>
                <MissingContactBadge :lead="l" class="mt-1" />
                <div v-if="l.email" class="wrap-anywhere text-xs text-slate-400">{{ l.email }}</div>
                <div v-if="requirementsLine(l)" class="truncate text-xs text-slate-400"
                     :title="requirementsLine(l, Infinity, Infinity)">{{ requirementsLine(l) }}</div>
              </div>
              <div class="flex flex-wrap items-center gap-1 sm:flex-col sm:items-end">
                <StageBadge :stage="l.stage" />
                <RepeatEnquiryBadge :info="l.repeat_enquiry" />
              </div>
            </div>
          </div>

          <dl class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-1 text-xs md:grid-cols-[6rem_minmax(0,1fr)_6rem_minmax(0,1fr)] md:gap-y-2">
            <dt class="text-slate-400">Project</dt><dd class="text-right md:text-left">{{ l.project?.name }}</dd>
            <dt class="text-slate-400">Source</dt>
            <dd class="text-right md:text-left">
              {{ options.sources[l.source] }}
              <span v-if="brokerLabel(l)" class="block text-slate-400">{{ brokerLabel(l) }}</span>
            </dd>
            <template v-if="isAdmin">
              <dt class="text-slate-400">Assigned to</dt>
              <dd class="text-right md:text-left"><AssignedTo :user="l.owner" /></dd>
            </template>
            <dt class="text-slate-400">Created</dt><dd class="text-right md:text-left">{{ fmtDate(l.created_at) }}</dd>
            <dt class="text-slate-400">Days in stage</dt>
            <dd class="text-right md:text-left font-semibold" :class="ageClass(l.days_in_stage)">
              {{ l.days_in_stage === null ? '—' : l.days_in_stage + 'd' }}
            </dd>
          </dl>

          <div class="mt-3 flex gap-2 border-t border-slate-100 pt-3">
            <button class="btn-xs flex-1" @click="openView(l.id)">View</button>
            <button v-if="canEdit" class="btn-xs flex-1" @click="openEdit(l)">Edit</button>
            <button v-if="isAdmin" class="btn-xs flex-1 hover:!border-rose-600 hover:!text-rose-700"
                    @click="confirmDelete(l)">Delete</button>
          </div>
        </div>
      </div>

      <!-- pagination -->
      <div class="flex flex-col items-start gap-3 px-4 py-3.5 text-sm text-slate-500 sm:flex-row sm:items-center sm:justify-between">
        <span>Showing {{ leads.from ?? 0 }}–{{ leads.to ?? 0 }} of {{ leads.total }} leads</span>
        <div class="flex flex-wrap gap-1">
          <Link v-for="link in leads.links" :key="link.label" :href="link.url ?? ''"
                class="rounded-md border px-2.5 py-1 text-xs"
                :class="[link.active ? 'border-slate-900 bg-slate-900 text-white' : 'border-slate-200 bg-white',
                         !link.url ? 'pointer-events-none opacity-40' : '']"
                preserve-scroll v-html="link.label" />
        </div>
      </div>
    </div>

    <BulkWhatsAppModal :show="bulkOpen" :mode="bulkMode" :lead-ids="ticked"
                       :count="bulkMode === 'selected' ? ticked.length : leads.total"
                       :tags="whatsappTags" @close="bulkOpen = false" />
    <LeadFormModal :show="formOpen" :lead="editing" :options="options" @close="formOpen = false" />
    <LeadViewModal :show="viewOpen" :lead-id="viewId" :options="options"
                   @close="viewOpen = false" @edit="editFromView" />
    <ConfirmDialog
      :show="confirmOpen" :processing="processing"
      title="Delete this lead?"
      :message="`${deleting?.full_name} · ${deleting?.mobile_number} will be removed from all lists and reports.`"
      confirm-text="Delete lead"
      @close="confirmOpen = false" @confirm="doDelete"
    />
  </AppLayout>
</template>
