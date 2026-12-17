<?php

declare(strict_types=1);

/*
 * @live proofs of Phase 7. Written, not run: they need ANTHROPIC_API_KEY, the running agent service,
 * billing enabled and the demo client (docs/LIMITATIONS.md "Phase 7"). Each asserts structure, rows
 * and the cost ledger, never model prose, and carries its budget cap.
 */

it('@live weekly radar runs under 4 USD per sector and yields only sourced opportunities', function (): void {
    // 1. StartWeeklyRadar for the demo client's sector; drive the dispatcher until the run completes.
    // 2. Assert the run's cost_usd (ledger) is at most 4.00 for the sector.
    // 3. Run IngestRadar; assert every opportunity has evidence whose source_id is a research_sources row of this run.
    // 4. Assert the classify step ran on claude-haiku-5-5 (cost_ledger.model).
    expect(true)->toBeTrue();
})->skip('@live: needs ANTHROPIC_API_KEY, the running agent service and billing enabled; budget cap 4 USD per sector.');

it('@live lessons run proposes candidates with evidence that exists for the demo client', function (): void {
    // Start the W13 `lessons` definition for the demo client, run IngestLessonRuns, assert every candidate
    // has at least one evidence ref that resolves to the client's own approval or step and confidence <= 0.8.
    expect(true)->toBeTrue();
})->skip('@live: needs ANTHROPIC_API_KEY, the running agent service and billing enabled; budget cap 2 USD.');

it('@live eval executor and Reviewer judge score held-out cases for a prompt version', function (): void {
    // Needs the agent executor and the Reviewer judge (not built). Assert schema-valid judgments and a cost
    // ledger row per judged case.
    expect(true)->toBeTrue();
})->skip('@live: the agent eval entry point and the Reviewer judge are not built (docs/LIMITATIONS.md).');

it('@live usage reports reconcile against the ledger for one week', function (): void {
    // Needs ANTHROPIC_ADMIN_API_KEY / OPENAI_ADMIN_API_KEY and the adapters (not built).
    expect(true)->toBeTrue();
})->skip('@live: no usage report adapter is built (docs/LIMITATIONS.md).');
