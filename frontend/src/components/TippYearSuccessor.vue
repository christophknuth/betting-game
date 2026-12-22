<template>
  <div class="card section">
    <h3>Nachfolger</h3>

    <p
      v-if="followed"
      class="state note"
    >
      <strong>{{ current.name }} ist gefolgt.</strong> Der Wechsel hat bereits stattgefunden und
      lässt sich nicht mehr umplanen.
    </p>

    <template v-else>
      <p
        v-if="!current"
        class="state warning"
      >
        <strong>Noch kein Nachfolger festgelegt.</strong> Ab dem {{ formatDate(changeDay) }}
        {{ year.status === 'running' ? `wird ${year.name} automatisch abgeschlossen. Danach` : '' }}
        läuft kein Tippjahr, bis eines gestartet wird.
      </p>
      <template v-else>
        <p class="state note">
          Ab dem {{ formatDate(changeDay) }} wird
          <template v-if="year.status === 'running'">
            {{ year.name }} automatisch abgeschlossen und {{ current.name }} gestartet.
          </template>
          <template v-else>
            {{ current.name }} automatisch gestartet, sofern dann kein anderes Tippjahr läuft.
          </template>
          Ausgeschüttet wird nicht von selbst.
        </p>
        <p
          v-if="!current.betPeriodCount"
          class="state warning"
        >
          <strong>{{ current.name }} hat noch keine Tippperioden.</strong> Ohne sie wird es nicht
          gestartet, sondern erst, sobald welche angelegt sind.
        </p>
      </template>

      <form
        v-if="current || candidates.length"
        class="field-inline"
        @submit.prevent="submit"
      >
        <div class="field">
          <label :for="`successor-${year.tippYearId}`">Nächstes Tippjahr</label>
          <select
            :id="`successor-${year.tippYearId}`"
            v-model="chosen"
          >
            <option value="">
              keiner
            </option>
            <option
              v-for="candidate in candidates"
              :key="candidate.tippYearId"
              :value="String(candidate.tippYearId)"
            >
              {{ candidate.name }}
            </option>
          </select>
        </div>
        <button
          class="btn-primary"
          type="submit"
          :disabled="command.pending || chosen === assigned"
        >
          {{ command.pending ? 'Wird gesendet …' : 'Speichern' }}
        </button>
        <CommandFeedback :command="command" />
      </form>
      <p
        v-else
        class="hint"
      >
        Es gibt kein geplantes Tippjahr, das danach beginnt. Unter
        <strong>Neues Tippjahr</strong> lässt sich eines anlegen.
      </p>
    </template>
  </div>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import CommandFeedback from '@/components/CommandFeedback.vue'
import api from '@/services/api'
import { useCommand } from '@/composables/useCommand'
import { formatDate } from '@/support/format'
import { dayAfter } from '@/support/tippYearSuggestion'

/**
 * B-19: which tipp year comes next.
 *
 * The change itself (B-20) is made by a machine the day after this year ends,
 * when nobody is looking. This card is where it says beforehand what it will
 * do, and what keeps it from doing it.
 */
const props = defineProps({
  year: { type: Object, required: true },
  years: { type: Array, required: true }
})

const emit = defineEmits(['changed'])

const command = useCommand()

const assigned = computed(() => props.year.successorId === null ? '' : String(props.year.successorId))
const chosen = ref(assigned.value)
watch(assigned, value => {
  chosen.value = value
})

const current = computed(() =>
  props.years.find(candidate => candidate.tippYearId === props.year.successorId) ?? null
)
const followed = computed(() => current.value !== null && current.value.status !== 'planned')
const changeDay = computed(() => dayAfter(props.year.endDate))

// The API's rules, so that nothing is offered it would refuse. It still decides.
const candidates = computed(() => {
  const taken = props.years
    .filter(other => other.tippYearId !== props.year.tippYearId)
    .map(other => other.successorId)

  return props.years.filter(candidate =>
    candidate.status === 'planned' &&
    candidate.startDate > props.year.endDate &&
    !taken.includes(candidate.tippYearId)
  )
})

async function submit() {
  const accepted = await command.run(key => api.admin.assignSuccessor(
    props.year.tippYearId,
    { successorId: chosen.value === '' ? null : Number(chosen.value) },
    key
  ))

  if (accepted) {
    emit('changed')
  }
}
</script>
