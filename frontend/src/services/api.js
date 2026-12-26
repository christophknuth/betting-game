import axios from 'axios'
import * as keycloakService from './keycloak'

const client = axios.create({
  baseURL: '/api',
  headers: {
    'Content-Type': 'application/json'
  }
})

// Add auth token to requests
client.interceptors.request.use(
  async config => {
    if (keycloakService.isAuthenticated()) {
      try {
        // Refreshes only if the token expires within the next 5 seconds.
        await keycloakService.updateToken(5)
        const token = keycloakService.getToken()

        if (token) {
          config.headers.Authorization = `Bearer ${token}`
        }
      } catch (error) {
        // The refresh token is gone too - the session really has ended, and
        // this is the one place that can tell. Sending the user to log in
        // again here is what keeps the response interceptor below from having
        // to guess at it.
        console.error('Token refresh failed, session has ended:', error)
        keycloakService.login()
      }
    }

    return config
  },
  error => Promise.reject(error)
)

// Handle auth errors
client.interceptors.response.use(
  response => response,
  error => {
    // Only 401 means the token was rejected. A 503 says the API could not reach
    // Keycloak at all - throwing the token away and logging in again would send
    // the user to the very service we already know is down.
    //
    // And even a 401 only warrants a login when we have no session. If Keycloak
    // considers us logged in and the API still rejects the token, logging in
    // again produces the *same* token: the SPA sends the user to Keycloak,
    // Keycloak sees its session and sends them straight back, and the next
    // request starts the round again - a redirect loop in which the actual
    // error is visible for a fraction of a second.
    //
    // That case is a configuration fault, most likely an `iss` the API does not
    // expect, and it has to stay on screen where someone can read it.
    if (error.response?.status === 401 && !keycloakService.isAuthenticated()) {
      keycloakService.login()
    }

    return Promise.reject(error)
  }
)

/**
 * Drops empty query parameters instead of sending `?status=`.
 *
 * The API reads an absent parameter as "no filter" and an empty one as a filter
 * for the empty string, so a blank select must not reach the URL at all.
 */
const query = (values = {}) => ({
  params: Object.fromEntries(
    Object.entries(values).filter(([, value]) => value !== null && value !== undefined && value !== '')
  )
})

/**
 * The Idempotency-Key header (OPS-02) that makes a command repeatable.
 *
 * The key is passed in rather than minted here: only the caller knows whether a
 * second call is a retry of the same intent or a new command. See
 * `composables/useCommand.js`, which owns that decision.
 */
const command = (idempotencyKey) =>
  idempotencyKey ? { headers: { 'Idempotency-Key': idempotencyKey } } : {}

export default {
  health() {
    return client.get('/health')
  },

  // --- Participant, read only (B-01 to B-04) ---

  getBetRow(participantId, betPeriodId = null) {
    return client.get(`/participants/${participantId}/bet-row`, query({ betPeriodId }))
  },

  getMemberships(participantId, tippYearId = null) {
    return client.get(`/participants/${participantId}/memberships`, query({ tippYearId }))
  },

  getFees(participantId, filters = {}) {
    return client.get(`/participants/${participantId}/fees`, query(filters))
  },

  getPayoutShare(participantId, tippYearId = null) {
    return client.get(`/participants/${participantId}/payout-share`, query({ tippYearId }))
  },

  // --- Tipp year, shared result (B-05) ---

  getDraws(tippYearId, filters = {}) {
    return client.get(`/tipp-years/${tippYearId}/draws`, query(filters))
  },

  /** B-30: the tickets of a year with every row on them. Members and the administrator. */
  getTickets(tippYearId) {
    return client.get(`/tipp-years/${tippYearId}/tickets`)
  },

  // --- Self-registration (E1-01) ---

  /**
   * The two calls an account without a participant may make. The account
   * itself comes from the token - there is nothing to pass.
   */
  register(data, idempotencyKey) {
    return client.post('/registrations', data, command(idempotencyKey))
  },

  getMyRegistration() {
    return client.get('/registrations/me')
  },

  // --- Operations (OPS-01) ---

  // Not admin-only: whoever issued the command may look up what became of it.
  getCommandStatus(commandId) {
    return client.get(`/commands/${commandId}`)
  },

  admin: {
    // --- Participants (B-21, B-25, B-33) ---

    /**
     * @param {string|null} status `active` for a picker - someone who has left
     *   or is still waiting for approval must not be offered, and B-11 refuses
     *   them anyway. `pending` is what E1-01 has brought in. Nothing shows all.
     */
    getParticipants(status = null) {
      return client.get('/admin/participants', query({ status }))
    },

    createParticipant(data, idempotencyKey) {
      return client.post('/admin/participants', data, command(idempotencyKey))
    },

    renameParticipant(participantId, data, idempotencyKey) {
      return client.put(`/admin/participants/${participantId}`, data, command(idempotencyKey))
    },

    // B-25. Inactive is not deleted: memberships, fees and rows of past years
    // stay, only new ones are refused.
    changeParticipantStatus(participantId, data, idempotencyKey) {
      return client.put(
        `/admin/participants/${participantId}/status`,
        data,
        command(idempotencyKey)
      )
    },

    /** B-33. `email: null` removes the address, and with it all mail. */
    setParticipantEmail(participantId, data, idempotencyKey) {
      return client.put(`/admin/participants/${participantId}/email`, data, command(idempotencyKey))
    },

    // --- Bet rows (B-06) ---

    /** Who has a row for the period, and which numbers. */
    getPeriodBetRows(betPeriodId) {
      return client.get(`/admin/bet-periods/${betPeriodId}/bet-rows`)
    },

    assignBetRow(participantId, data, idempotencyKey) {
      return client.put(
        `/admin/participants/${participantId}/bet-row`,
        data,
        command(idempotencyKey)
      )
    },

    // --- Fees (B-07) ---

    getFees(filters = {}) {
      return client.get('/admin/fees', query(filters))
    },

    recordFeePayment(feeId, data, idempotencyKey) {
      return client.put(`/admin/fees/${feeId}/payment`, data, command(idempotencyKey))
    },

    // --- Draws (B-08, B-09, B-28) ---

    recordDraw(data, idempotencyKey) {
      return client.post('/admin/draws', data, command(idempotencyKey))
    },

    /**
     * B-28: date, numbers and Superzahl as they should have been entered.
     *
     * Always all three, like recording one - the API takes a correction as a
     * statement of what is right, not as a list of what changed.
     */
    correctDraw(drawId, data, idempotencyKey) {
      return client.put(`/admin/draws/${drawId}`, data, command(idempotencyKey))
    },

    recordDrawWinnings(drawId, data, idempotencyKey) {
      return client.put(`/admin/draws/${drawId}/winnings`, data, command(idempotencyKey))
    },

    /** B-32: the imported quotes of a year, one entry per draw date. Not booked yet. */
    getDrawQuotes(tippYearId) {
      return client.get(`/admin/tipp-years/${tippYearId}/draw-quotes`)
    },

    // --- Tipp year (B-10 to B-14) ---

    getTippYears(status = null) {
      return client.get('/admin/tipp-years', query({ status }))
    },

    createTippYear(data, idempotencyKey) {
      return client.post('/admin/tipp-years', data, command(idempotencyKey))
    },

    // B-18. Every transition is allowed; only one year may be running.
    changeTippYearStatus(tippYearId, data, idempotencyKey) {
      return client.put(`/admin/tipp-years/${tippYearId}/status`, data, command(idempotencyKey))
    },

    // B-19. `{ successorId }`, null to take it away again.
    assignSuccessor(tippYearId, data, idempotencyKey) {
      return client.put(`/admin/tipp-years/${tippYearId}/successor`, data, command(idempotencyKey))
    },

    getBetPeriods(tippYearId) {
      return client.get(`/admin/tipp-years/${tippYearId}/bet-periods`)
    },

    createBetPeriod(tippYearId, data, idempotencyKey) {
      return client.post(
        `/admin/tipp-years/${tippYearId}/bet-periods`,
        data,
        command(idempotencyKey)
      )
    },

    addMember(tippYearId, data, idempotencyKey) {
      return client.post(`/admin/tipp-years/${tippYearId}/members`, data, command(idempotencyKey))
    },

    submitTicket(tippYearId, data, idempotencyKey) {
      return client.post(`/admin/tipp-years/${tippYearId}/tickets`, data, command(idempotencyKey))
    },

    /**
     * B-31: the whole ticket as it should read; what is left out is taken away.
     * The one exception is `rows`, which names only the rows with other numbers.
     */
    correctTicket(ticketId, data, idempotencyKey) {
      return client.put(`/admin/tickets/${ticketId}`, data, command(idempotencyKey))
    },

    /** B-13: who gets what, and what still stands in the way - booked or not. */
    getPayout(tippYearId) {
      return client.get(`/admin/tipp-years/${tippYearId}/payout`)
    },

    distributePayout(tippYearId, data, idempotencyKey) {
      return client.post(`/admin/tipp-years/${tippYearId}/payout`, data, command(idempotencyKey))
    },

    /**
     * B-29: `{ reason, draws?, payments? }`. Each draw carries its id and the
     * same winnings recordDrawWinnings takes, each payment a settled fee and
     * the day it had been paid; without either, only the shares are worked out
     * again.
     */
    correctPayout(tippYearId, data, idempotencyKey) {
      return client.put(`/admin/tipp-years/${tippYearId}/payout`, data, command(idempotencyKey))
    },

    // --- Operations (OPS-03, OPS-04) ---

    getAuditTrail(aggregateType, aggregateId) {
      return client.get(`/admin/audit/${aggregateType}/${aggregateId}`)
    },

    getProjections() {
      return client.get('/admin/projections')
    },

    // Not a command: a rebuild changes no domain state, so it carries no key.
    rebuildProjection(name) {
      return client.post(`/admin/projections/${name}/rebuild`)
    }
  }
}
