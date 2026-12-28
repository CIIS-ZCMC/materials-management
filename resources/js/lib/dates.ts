// Today's date as YYYY-MM-DD in the browser's own time zone (what a date picker's `max` expects; toISOString() would use UTC).
export function todayLocal(): string {
    const d = new Date();
    const pad = (n: number) => String(n).padStart(2, '0');

    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
}

// True when a date picker's value (YYYY-MM-DD) is after today. Empty (nothing typed, or only half typed) is not. The picker's `max`
// only limits the calendar, a date can still be typed, so screens use this to say so at once. The server refuses it too.
export function isFutureDate(value: string): boolean {
    return value !== '' && value > todayLocal();
}

// The same for a date-time picker (YYYY-MM-DDTHH:mm).
export function nowLocal(): string {
    const d = new Date();
    const pad = (n: number) => String(n).padStart(2, '0');

    return `${todayLocal()}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
}
