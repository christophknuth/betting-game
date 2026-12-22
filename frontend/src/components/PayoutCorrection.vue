<template>
  <div class="card section">
    <h3>Ausschüttung korrigieren</h3>
    <!-- What is booked at the moment, handed in by the page -->
    <slot />
    <p class="state note">
      Hier werden die Anteile neu berechnet, etwa weil jemand eine Gebühr nachgezahlt hat.
      War der Gewinn einer Ziehung falsch, lässt er sich unter
      <RouterLink :to="{ name: 'AdminDraws' }">
        Ziehungen
      </RouterLink>
      ändern — die Anteile ändern sich dann mit.
    </p>
    <form @submit.prevent="submit">
      <div class="field">
        <label for="pc-reason">Begründung</label>
        <textarea
          id="pc-reason"
          v-model="reason"
          rows="2"
          required
        />
        <span class="hint">
          Bleibt zusammen mit der bisherigen Verteilung in der Event-Historie sichtbar.
        </span>
      </div>
      <button
        class="btn-danger"
        type="submit"
        :disabled="command.pending || !reason.trim()"
      >
        {{ command.pending ? 'Wird gesendet …' : 'Anteile neu berechnen' }}
      </button>
      <CommandFeedback :command="command" />
    </form>
  </div>
</template>

<script setup>
import { ref } from 'vue'
import { RouterLink } from 'vue-router'
import CommandFeedback from '@/components/CommandFeedback.vue'
import api from '@/services/api'
import { useCommand } from '@/composables/useCommand'

/**
 * B-29, the half without new winnings: work the shares out again.
 *
 * There is no field for an amount, on purpose. Shares are never typed in - they
 * follow from the winnings, from who still plays and from who paid, and a
 * mistake is put right in whichever of those it was made.
 */
const props = defineProps({
  tippYearId: { type: Number, required: true }
})

const emit = defineEmits(['corrected'])

const command = useCommand()
const reason = ref('')

async function submit() {
  if (!reason.value.trim()) {
    return
  }

  const accepted = await command.run(
    key => api.admin.correctPayout(props.tippYearId, { reason: reason.value.trim() }, key)
  )

  // Refused, the text stays: the reason is still the right one.
  if (accepted) {
    reason.value = ''
    emit('corrected')
  }
}
</script>
