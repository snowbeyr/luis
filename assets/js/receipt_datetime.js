(function (global) {
    /**
     * Formats receipt timestamps into 12-hour Manila time (e.g. "Nov 29, 2026 07:18 PM")
     * without 24-hour military time or fractional milliseconds/microseconds.
     */
    function formatReceiptDateTime(rawValue) {
        if (rawValue === null || rawValue === undefined) return 'N/A';

        if (rawValue instanceof Date) {
            return formatManilaDateObj(rawValue, true);
        }

        const str = String(rawValue).trim();
        if (str === '' || str.toUpperCase() === 'N/A') return 'N/A';

        // Already in readable 12-hour format (e.g. "Nov 29, 2026 07:18 PM")
        if (/^[A-Za-z]{3}\s+\d{1,2},\s+\d{4}\s+\d{1,2}:\d{2}\s+[AP]M$/i.test(str)) {
            return str;
        }

        // Date-only value "YYYY-MM-DD"
        const dateOnlyMatch = str.match(/^(\d{4})-(\d{2})-(\d{2})$/);
        if (dateOnlyMatch) {
            const d = new Date(Date.UTC(Number(dateOnlyMatch[1]), Number(dateOnlyMatch[2]) - 1, Number(dateOnlyMatch[3]), 12, 0, 0));
            return formatManilaDateObj(d, false);
        }

        // PostgreSQL naive UTC timestamp: "YYYY-MM-DD HH:MM:SS(.microseconds)?"
        const pgNaiveMatch = str.match(/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})(?::(\d{2}))?(?:\.\d+)?$/);
        if (pgNaiveMatch) {
            const sec = pgNaiveMatch[3] || '00';
            const d = new Date(`${pgNaiveMatch[1]}T${pgNaiveMatch[2]}:${sec}Z`);
            if (!isNaN(d.getTime())) {
                return formatManilaDateObj(d, true);
            }
        }

        // Timezone-aware or ISO string (strip excessive sub-millisecond fractional digits if present)
        const normalized = str.replace(/(\.\d{3})\d+(?=(Z|[+-]\d{2}:?\d{2})?$)/, '$1');
        const parsed = new Date(normalized);
        if (!isNaN(parsed.getTime())) {
            return formatManilaDateObj(parsed, true);
        }

        return str;
    }

    function formatManilaDateObj(dateObj, includeTime) {
        if (!(dateObj instanceof Date) || isNaN(dateObj.getTime())) return 'N/A';

        const options = {
            timeZone: 'Asia/Manila',
            month: 'short',
            day: '2-digit',
            year: 'numeric'
        };
        if (includeTime) {
            options.hour = '2-digit';
            options.minute = '2-digit';
            options.hour12 = true;
        }

        const parts = new Intl.DateTimeFormat('en-US', options).formatToParts(dateObj);
        const map = {};
        for (const p of parts) {
            map[p.type] = p.value;
        }

        const datePart = `${map.month} ${map.day}, ${map.year}`;
        if (!includeTime) return datePart;

        const period = (map.dayPeriod || '').toUpperCase();
        return `${datePart} ${map.hour}:${map.minute} ${period}`.trim();
    }

    global.formatReceiptDateTime = formatReceiptDateTime;
})(window);
