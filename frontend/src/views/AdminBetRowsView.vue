<template>
  <div class="page-header">
    <div>
      <h1>Tippreihe zuordnen</h1>
      <p class="subtitle">
        Pro Teilnehmer und Periode genau eine Reihe. In der Basisversion ist das der einzige
        Schreibzugriff auf einen Teilnehmer — Selbstverwaltung ist E1.
      </p>
    </div>
  </div>

  <div class="card section">
    <h3>Tippperiode wählen</h3>

    <div class="field-inline">
      <div class="field">
        <label for="tippYear">Tippjahr</label>
        <select
          id="tippYear"
          v-model="tippYearId"
        >
          <option value="">
            bitte wählen
          </option>
          <option
            v-for="year in tippYears"
            :key="year.tippYearId"
            :value="year.tippYearId"
          >
            {{ year.name }} (#{{ year.tippYearId }})
          </option>
        </select>
      </div>

      <div class="field">
        <label for="betPeriod">Tippperiode</label>
        <select
          id="betPeriod"
          v-model="form.betPeriodId"
          :disabled="!betPeriods.length"
        >
          <option value="">
            bitte wählen
          </option>
          <option
            v-for="period in betPeriods"
            :key="period.betPeriodId"
            :value="period.betPeriodId"
          >
            {{ period.name }} ({{ formatDate(period.startDate) }} – {{ formatDate(period.endDate) }})
          </option>
        </select>
      </div>
    </div>

    <div
      v-if="years.error"
      class="state error"
    >
      {{ years.error }}
    </div>
    <div
      v-else-if="periods.error"
      class="state error"
    >
      {{ periods.error }}
    </div>
    <div
      v-else-if="tippYearId && !periods.loading && !betPeriods.length"
      class="state empty"
    >
      Für dieses Tippjahr ist keine Periode angelegt. Ohne Periode gibt es keine Reihe.
    </div>
  </div>

  <div
    v-if="form.betPeriodId"
    class="card section"
  >
    <h3>Reihen dieser Periode</h3>
    <div
      v-if="rows.error || people.error"
      class="state error"
    >
      {{ rows.error ?? people.error }}
    </div>
    <div
      v-else-if="!overview"
      class="state loading"
    >
      Wird geladen …
    </div>
    <div
      v-else
      class="table-wrap"
    >
      <table class="data assigned">
        <thead>
          <tr>
            <th scope="col">
              Teilnehmer
            </th>
            <th scope="col">
              Zahlen
            </th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="entry in overview"
            :key="entry.participantId"
          >
            <td>{{ entry.displayName }} (#{{ entry.participantId }})</td>
            <td>
              <span
                v-if="entry.numbers"
                class="numbers small"
              >
                <span
                  v-for="number in entry.numbers"
                  :key="number"
                  class="ball"
                >{{ number }}</span>
              </span>
              <span
                v-else
                class="badge open"
              >noch keine Reihe</span>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>

  <!-- B-06 -->
  <div class="card section">
    <h3>Reihe eintragen</h3>

    <form @submit.prevent="assign">
      <div class="field">
        <label for="participantId">Teilnehmer</label>
        <select
          id="participantId"
          v-model="form.participantId"
          required
        >
          <option value="">
            bitte wählen
          </option>
          <option
            v-for="participant in participants"
            :key="participant.participantId"
            :value="participant.participantId"
          >
            {{ participant.displayName }} (#{{ participant.participantId }}){{ rowOf(participant.participantId) ? ' – hat eine Reihe' : '' }}
          </option>
        </select>
      </div>

      <p
        v-if="existing"
        class="state note existing"
      >
        <strong>{{ existing.displayName }} hat für diese Periode schon eine Reihe.</strong>
        Sie ist unten angekreuzt. Regulär wechselt sie erst mit der nächsten Periode; wer sie
        jetzt ersetzt, gibt einen Grund an. Schon abgegebene Scheine ändern sich dadurch nicht.
      </p>

      <div class="field">
        <span class="label">Sechs Zahlen</span>
        <NumberGrid v-model="form.numbers" />
      </div>

      <div
        v-if="existing || rows.error"
        class="field"
      >
        <label for="replaceReason">Grund der Ersetzung</label>
        <input
          id="replaceReason"
          v-model="form.replaceReason"
          :required="existing !== null"
        >
        <span
          v-if="!existing"
          class="hint"
        >
          Nur nötig, wenn schon eine Reihe zugeordnet ist.
        </span>
      </div>

      <button
        class="btn-primary"
        :disabled="command.pending || rows.loading || !form.betPeriodId || form.numbers.length !== 6 || unchanged"
        type="submit"
      >
        {{ command.pending ? 'Wird gesendet …' : existing ? 'Reihe ersetzen' : 'Reihe zuordnen' }}
      </button>

      <CommandFeedback :command="command" />
    </form>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue'
import CommandFeedback from '@/components/CommandFeedback.vue'
import NumberGrid from '@/components/NumberGrid.vue'
import api from '@/services/api'
import { useCommand, useQuery } from '@/composables/useCommand'
import { formatDate } from '@/support/format'

const years = useQuery()
const periods = useQuery()
const people = useQuery()
const rows = useQuery()
const command = useCommand()

const tippYearId = ref('')

const form = reactive({
  participantId: '',
  betPeriodId: '',
  numbers: [],
  replaceReason: ''
})

const tippYears = computed(() => years.data?.tippYears ?? [])
const betPeriods = computed(() => periods.data?.betPeriods ?? [])
const participants = computed(() => people.data?.participants ?? [])

// Nothing while they load: what is there then belongs to the period before.
const assigned = computed(() => (rows.loading ? [] : rows.data?.betRows ?? []))

const rowOf = participantId => assigned.value.find(row => row.participantId === participantId) ?? null

const existing = computed(() => rowOf(form.participantId))

const unchanged = computed(() =>
  existing.value !== null && existing.value.numbers.join() === form.numbers.join()
)

/**
 * Everybody who could have a row, and everybody who has one: somebody who has
 * become inactive is no longer offered in the select, but their row is there.
 */
const overview = computed(() => {
  if (rows.loading || !rows.data || !people.data) {
    return null
  }

  const active = participants.value.map(participant => rowOf(participant.participantId) ?? participant)
  const others = assigned.value.filter(
    row => !participants.value.some(participant => participant.participantId === row.participantId)
  )

  return [...active, ...others]
})

const loadRows = () => rows.load(() => api.admin.getPeriodBetRows(form.betPeriodId))

function startOver() {
  form.numbers = [...(existing.value?.numbers ?? [])]
  form.replaceReason = ''
}

watch(() => form.participantId, startOver)

// The same person can have a row in one period and none in the next. Numbers
// already picked for somebody without one stay - they are still wanted.
watch(existing, (now, before) => {
  if (now !== null || before !== null) {
    startOver()
  }
})

watch(() => form.betPeriodId, () => {
  if (form.betPeriodId) {
    loadRows()
  }
})

function loadPeriods() {
  form.betPeriodId = ''

  if (tippYearId.value) {
    periods.load(() => api.admin.getBetPeriods(tippYearId.value))
  }
}

// Through the watcher rather than @change on the select, so that loading is
// driven the same way in every view.
watch(tippYearId, loadPeriods)

async function assign() {
  // No parsing and no check of the six numbers left to do here: the grid hands
  // over six distinct numbers from 1 to 49, ascending, or the submit button is
  // not enabled at all.
  const accepted = await command.run(key => api.admin.assignBetRow(form.participantId, {
    betPeriodId: Number(form.betPeriodId),
    numbers: [...form.numbers],
    ...(form.replaceReason === '' ? {} : { replaceReason: form.replaceReason })
  }, key))

  if (accepted) {
    // The list the administrator is looking at is stale the moment this
    // succeeds, and the row just entered is what the form starts from now.
    loadRows()
  }
}

onMounted(() => {
  years.load(() => api.admin.getTippYears())
  // Only the ones still playing: this is a picker, and a row for someone who
  // has left the syndicate is not something to make easy (B-25).
  people.load(() => api.admin.getParticipants('active'))
})
</script>

<style scoped>
.existing {
  margin-bottom: 1rem;
}
</style>
