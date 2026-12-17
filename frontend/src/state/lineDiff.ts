export type DiffLine = { kind: "same" | "added" | "removed"; text: string };

/** A line diff by longest common subsequence. Prompts are a few hundred lines, so O(n*m) is fine. */
export function lineDiff(older: string, newer: string): DiffLine[] {
    const a = older.split("\n");
    const b = newer.split("\n");
    const lcs: number[][] = Array.from({ length: a.length + 1 }, () => new Array<number>(b.length + 1).fill(0));
    for (let i = a.length - 1; i >= 0; i--)
        for (let j = b.length - 1; j >= 0; j--)
            lcs[i]![j] = a[i] === b[j] ? lcs[i + 1]![j + 1]! + 1 : Math.max(lcs[i + 1]![j]!, lcs[i]![j + 1]!);
    const out: DiffLine[] = [];
    let i = 0;
    let j = 0;
    while (i < a.length && j < b.length) {
        if (a[i] === b[j]) {
            out.push({ kind: "same", text: a[i]! });
            i++;
            j++;
        } else if (lcs[i + 1]![j]! >= lcs[i]![j + 1]!) out.push({ kind: "removed", text: a[i++]! });
        else out.push({ kind: "added", text: b[j++]! });
    }
    while (i < a.length) out.push({ kind: "removed", text: a[i++]! });
    while (j < b.length) out.push({ kind: "added", text: b[j++]! });
    return out;
}
