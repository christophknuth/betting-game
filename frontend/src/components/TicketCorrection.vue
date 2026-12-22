<template>
  <form
    class="section correction"
    @submit.prevent="submit"
  >
    <h4>Schein korrigieren</h4>
    <p class="state note">
      Der Schein wird so gespeichert, wie er hier steht. Die Treffer seiner Ziehungen werden
      neu berechnet. Ändern sich Laufzeit oder Ziehungstage, ändern sich auch die Gebühren:
      Wer schon bezahlt hat, schuldet nur die Differenz, und was zu viel bezahlt wurde, wird
      mit der Ausschüttung gutgeschrieben.
    </p>

    <TicketFields
      v-model:ticket="form"
      :year="year"
      :id-prefix="`ticket-${ticket.ticketId}`"
      :has-laufzeit="ticket.durationWeeks !== null"
    />

    <div class="field">
      <span class="label">Zahlen auf dem Schein</span>
      <div
        v-for="row in ticket.rows"
        :key="row.betRowId"
        class="slip-row"
      >
        <span class="who">{{ row.displayName }}</span>
        <div
          v-if="numbers[row.betRowId]"
          class="picker"
        >
          <NumberGrid v-model="numbers[row.betRowId]" />
        </div>
        <template v-else>
          <span class="numbers small">
            <span
              v-for="number in row.numbers"
              :key="number"
              class="ball"
            >{{ number }}</span>
          </span>
          <button
            type="button"
            class="btn-link edit-row"
            :aria-label="`Zahlen von ${row.displayName} ändern`"
            @click="numbers[row.betRowId] = [...row.numbers]"
          >
            ändern
          </button>
        </template>
      </div>
      <span class="hint">
        Gilt nur für diesen Schein. Die Reihe für künftige Scheine steht unter „Tippreihen“.
      </span>
    </div>

    <div class="actions">
      <button
        class="btn-primary"
        type="submit"
        :disabled="command.pending || !complete"
      >
        {{ command.pending ? 'Wird gesendet …' : 'Korrektur speichern' }}
      </button>
      <button
        class="btn-secondary"
        type="button"
        @click="$emit('close')"
      >
        Abbrechen
      </button>
    </div>
    <CommandFeedback :command="command" />
  </form>
</template>

<script setup>
import { computed, reactive, ref } from 'vue'
import CommandFeedback from '@/components/CommandFeedback.vue'
import NumberGrid from '@/components/NumberGrid.vue'
import TicketFields from '@/components/TicketFields.vue'
import api from '@/services/api'
import { useCommand } from '@/composables/useCommand'
import { ticketForm, ticketPayload } from '@/support/ticket'

/** B-31. Works on a copy: the list behind it is loaded again after every command. */
const props = defineProps({
  ticket: { type: Object, required: true },
  year: { type: Object, required: true }
})

const emit = defineEmits(['corrected', 'close'])

const command = useCommand()
const form = ref(ticketForm(props.ticket))

/** Bet row id => the numbers being picked, for the rows somebody opened. */
const numbers = reactive({})

const complete = computed(() => Object.values(numbers).every(picked => picked.length === 6))

async function submit() {
  const accepted = await command.run(key => api.admin.correctTicket(props.ticket.ticketId, {
    ...ticketPayload(form.value),
    rows: Object.entries(numbers).map(([betRowId, picked]) => ({
      betRowId: Number(betRowId),
      numbers: [...picked]
    }))
  }, key))

  if (accepted) {
    emit('corrected', accepted.details)
  }
}
</script>

<style scoped>
.correction {
  border-left: 3px solid var(--gray-300);
  padding-left: 1rem;
}

.slip-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.5rem 1rem;
  margin-bottom: 0.5rem;
}

.who {
  min-width: 10rem;
}

/* A line of its own: beside a name the grid shrinks to what its digits need */
.picker {
  flex: 1 1 100%;
}

.state.note {
  margin-bottom: 1rem;
}
</style>
