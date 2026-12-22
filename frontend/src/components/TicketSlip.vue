<template>
  <div>
    <dl class="facts section">
      <dt>Losnummer</dt>
      <dd>{{ ticket.lotteryReference ?? 'nicht erfasst' }}</dd>

      <dt>Superzahl</dt>
      <dd>
        {{ ticket.superzahl ?? '–' }}
        <span
          v-if="ticket.superzahl === null"
          class="missing"
        >
          nicht erfasst — ohne sie erreicht keine Reihe eine Klasse mit Superzahl
        </span>
      </dd>
    </dl>

    <ul class="slip">
      <li
        v-for="row in ticket.rows"
        :key="row.betRowId"
        :class="{ own: row.participantId === participantId }"
      >
        <span class="who">
          {{ row.displayName }}
          <span
            v-if="row.participantId === participantId"
            class="badge ok"
          >eigene Reihe</span>
        </span>
        <span class="numbers small">
          <span
            v-for="number in row.numbers"
            :key="number"
            class="ball"
          >{{ number }}</span>
        </span>
      </li>
    </ul>
  </div>
</template>

<script setup>
/**
 * B-30: what is on the slip, laid out for comparing it with the one in hand.
 *
 * No hits and no amounts - DrawRows does those, and it needs a draw. This is
 * for the days before there is one, while a mistake can still be put right.
 */
defineProps({
  ticket: { type: Object, required: true },
  /** Whose row to mark; nobody's in the admin area. */
  participantId: { type: Number, default: null }
})
</script>

<style scoped>
.missing {
  color: var(--gray-600);
  font-weight: 400;
  font-size: 0.8125rem;
}

.slip {
  list-style: none;
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.slip li {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.5rem 1rem;
}

.slip .own {
  font-weight: 600;
}

.who {
  min-width: 14rem;
}
</style>
