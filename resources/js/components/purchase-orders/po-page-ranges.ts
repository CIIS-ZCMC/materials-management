// Step 4.8d: page ranges typed by a person ("4-6", "2, 9-10"). A small copy of App\Support\PageRanges::parse() so the screen
// can show "pages not marked yet" while the person types. The SERVER is the authority: it checks again on save.

export type Range = [number, number];

export function parseRanges(text: string): Range[] | null {
    let clean = text.trim().toLowerCase().replace(/[–—‑−]/g, '-');
    clean = clean.replace(/\bpages?\b|\bpp?\.?(?=\s*\d)/g, ' ').replace(/\s+to\s+/g, '-').replace(/\s*-\s*/g, '-').trim();

    if (clean === '') {
        return [];
    }

    const ranges: Range[] = [];

    for (const token of clean.split(/[\s,;]+/).filter(Boolean)) {
        const m = /^(\d{1,5})(?:-(\d{1,5}))?$/.exec(token);

        if (!m) {
            return null;
        }

        const from = Number(m[1]);
        const to = m[2] ? Number(m[2]) : from;

        if (from < 1 || to < from) {
            return null;
        }

        ranges.push([from, to]);
    }

    return mergeRanges(ranges);
}

export function mergeRanges(ranges: Range[]): Range[] {
    const sorted = [...ranges].sort((a, b) => a[0] - b[0] || a[1] - b[1]);
    const merged: Range[] = [];

    for (const [from, to] of sorted) {
        const last = merged[merged.length - 1];

        if (last && from <= last[1] + 1) {
            last[1] = Math.max(last[1], to);
        } else {
            merged.push([from, to]);
        }
    }

    return merged;
}

/** Every page inside the ranges, one by one. */
export function pagesOf(ranges: Range[]): number[] {
    const pages: number[] = [];

    ranges.forEach(([from, to]) => {
        for (let page = from; page <= to; page++) {
            pages.push(page);
        }
    });

    return pages;
}

export function formatRanges(ranges: Range[]): string {
    return ranges.map(([from, to]) => (from === to ? `${from}` : `${from}-${to}`)).join(', ');
}

/** The pages from 1 to total that no range covers, as text ("7-8, 15"). */
export function gapsText(covered: Range[], total: number): string {
    const taken = new Set<number>();

    covered.forEach(([from, to]) => {
        for (let page = from; page <= to; page++) {
            taken.add(page);
        }
    });

    const missing: Range[] = [];

    for (let page = 1; page <= total; page++) {
        if (!taken.has(page)) {
            missing.push([page, page]);
        }
    }

    return formatRanges(mergeRanges(missing));
}

// "Go to page N" in the combined PDF viewer of the Documents panel, from any component (the checklist, the contents list).
export const GOTO_EVENT = 'po-goto-page';

// Step 4.8e: "Identify" on a checklist row. fileId = the file whose page boxes to open; null = upload a file for this paper.
export const IDENTIFY_EVENT = 'po-identify-paper';
export type IdentifyRequest = { paper: string; fileId: number | null };

export function identifyPaper(detail: IdentifyRequest) {
    if (typeof window !== 'undefined') {
        window.dispatchEvent(new CustomEvent(IDENTIFY_EVENT, { detail }));
    }
}

export function goToCombinedPage(page: number | null) {
    if (page !== null && typeof window !== 'undefined') {
        window.dispatchEvent(new CustomEvent(GOTO_EVENT, { detail: { page } }));
    }
}

// The data the server sends (PoDocumentSectionService::data()).
export type SectionEntry = {
    paper_key: string;
    label: string;
    from: number;
    to: number;
    combined_from: number | null;
};

export type SectionFile = {
    single: boolean; // step 4.8e: one file per paper
    paper_key: string | null; // the paper of a single-paper file
    id: number;
    name: string;
    pages: number;
    combined_from: number | null;
    sections: SectionEntry[];
    texts: Record<string, string>;
    unmarked: string;
    hint: boolean;
};

export type PaperContent = SectionEntry & { file_id: number; file_name: string };

export type SectionsData = {
    can_edit: boolean;
    needs_reason: boolean;
    stale: boolean;
    lines: { key: string; label: string }[];
    files: SectionFile[];
    by_paper: Record<string, PaperContent[]>;
    would_mark: number;
};