<template>
  <div class="field-row">
    <div class="field">
      <label :for="`${idPrefix}-start`">Abgabe am</label>
      <input
        :id="`${idPrefix}-start`"
        v-model="ticket.periodStart"
        type="date"
        :disabled="!hasLaufzeit"
        required
      >
    </div>
    <template v-if="hasLaufzeit">
      <div class="field">
        <label :for="`${idPrefix}-weeks`">Laufzeit (Wochen)</label>
        <input
          :id="`${idPrefix}-weeks`"
          v-model="ticket.durationWeeks"
          type="number"
          min="1"
          max="52"
          required
        >
        <span class="hint">1–52, gezählt ab dem Abgabetag</span>
      </div>
      <div class="field">
        <label :for="`${idPrefix}-days`">Ziehungstage</label>
        <select
          :id="`${idPrefix}-days`"
          v-model="ticket.drawDays"
        >
          <option
            v-for="option in DRAW_DAY_OPTIONS"
            :key="option.value"
            :value="option.value"
          >
            {{ option.label }}
          </option>
        </select>
        <span class="hint">gezogen wird auch an Feiertagen</span>
      </div>
    </template>
    <div class="field">
      <label :for="`${idPrefix}-ref`">Losnummer / Referenz</label>
      <input
        :id="`${idPrefix}-ref`"
        v-model="ticket.lotteryReference"
      >
    </div>
    <div class="field">
      <label :for="`${idPrefix}-sz`">Superzahl</label>
      <input
        v-if="printed !== null"
        :id="`${idPrefix}-sz`"
        :value="printed"
        disabled
      >
      <input
        v-else
        :id="`${idPrefix}-sz`"
        v-model="ticket.superzahl"
        type="number"
        min="0"
        max="9"
      >
      <span class="hint">
        {{ printed === null ? 'letzte Ziffer der siebenstelligen Losnummer' : 'steht in der Losnummer' }}
      </span>
    </div>
  </div>

  <!--
    Zeitraum und Ziehungen werden nicht eingegeben, sondern berechnet — hier
    stehen sie, bevor der Schein abgeschickt wird, statt danach in der Tabelle.
  -->
  <p
    v-if="schedule !== null"
    class="state note"
  >
    Der Schein läuft bis <strong>{{ formatDate(schedule.periodEnd) }}</strong> und nimmt
    an <strong>{{ schedule.drawCount }}</strong> Ziehungen teil.
  </p>
  <p
    v-if="outsideTippYear"
    class="state note"
  >
    <strong>So wird der Schein nicht angenommen.</strong> Er muss ganz im Tippjahr
    liegen, also zwischen {{ formatDate(year.startDate) }} und
    {{ formatDate(year.endDate) }}.
  </p>
  <p
    v-if="applicableFee !== null"
    class="state note"
  >
    Für diesen Zeitraum gilt das <strong>{{ applicableFee.label }}</strong>
    Bearbeitungsentgelt von {{ formatAmount(applicableFee.amount) }} — einmal je
    Schein, zusätzlich zu den Reihenkosten.
  </p>
</template>

<script setup>
import { computed } from 'vue'
import { formatAmount, formatDate } from '@/support/format'
import { applicableProcessingFee } from '@/support/processingFee'
import { DRAW_DAY_OPTIONS, drawSchedule } from '@/support/drawSchedule'
import { superzahlOf } from '@/support/ticket'

/**
 * What a ticket is asked for, and what the API will make of it.
 *
 * Handing one in and correcting one share this for the reason DrawFields does:
 * a correction with other fields than the entry would be a second place for the
 * same rules. The form values are the caller's object (see support/ticket.js)
 * and are written to directly - five of them as single models would be five
 * lines at every use for the same thing.
 */
const props = defineProps({
  idPrefix: { type: String, required: true },
  year: { type: Object, required: true },
  /** False for a ticket from before the Laufzeit was recorded: it has none to correct. */
  hasLaufzeit: { type: Boolean, default: true }
})

const ticket = defineModel('ticket', { type: Object, required: true })

const printed = computed(() => superzahlOf(ticket.value.lotteryReference))

const schedule = computed(() => drawSchedule(
  ticket.value.periodStart,
  ticket.value.durationWeeks,
  ticket.value.drawDays
))

// The API refuses such a ticket; saying so here saves the round trip. Dates as
// 'YYYY-MM-DD' compare correctly as the strings they are.
const outsideTippYear = computed(() =>
  schedule.value !== null && (
    ticket.value.periodStart < props.year.startDate ||
    schedule.value.periodEnd > props.year.endDate
  )
)

// Shown while the form is being filled in, so the cost is visible before the
// ticket is submitted rather than after. The API decides the actual rate.
const applicableFee = computed(() => applicableProcessingFee(
  ticket.value.periodStart,
  schedule.value?.periodEnd,
  props.year
))
</script>

<style scoped>
.state.note {
  margin-bottom: 1rem;
}
</style>
