// Today's date as YYYY-MM-DD in the browser's own time zone (what a date picker's `max` expects; toISOString() would use UTC).
export function todayLocal(): string {
    const d = new Date();
    const pad = (n: number) => String(n).padStart(2, '0');

    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
}

// The same for a date-time picker (YYYY-MM-DDTHH:mm).
export function nowLocal(): string {
    const d = new Date();
    const pad = (n: number) => String(n).padStart(2, '0');

    return `${todayLocal()}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
}
