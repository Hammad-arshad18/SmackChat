/** The date some days after another, or before it. Dates are `YYYY-MM-DD`. */
export const dayAfter = (date, days) => new Date(Date.parse(`${date}T00:00:00Z`) + days * 86400000).toISOString().slice(0, 10);
