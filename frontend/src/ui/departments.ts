/** Department hues from docs/UI-UX.md, keyed by the department names the API returns. */
export const DEPARTMENT_HUES: Record<string, string> = {
    Management: "var(--dept-management)",
    "Research & Strategy": "var(--dept-research)",
    Creative: "var(--dept-creative)",
    Production: "var(--dept-production)",
    "Advertising & Analytics": "var(--dept-advertising)",
};

/** Display order: Management first, then the floor plan's departments. */
export const DEPARTMENT_ORDER = [
    "Management",
    "Research & Strategy",
    "Creative",
    "Production",
    "Advertising & Analytics",
];

export function departmentHue(department: string | null | undefined): string {
    return (department && DEPARTMENT_HUES[department]) || "var(--text-3)";
}
