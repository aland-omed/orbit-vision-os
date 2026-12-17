# Roadmap

Orbit Vision OS was built in nine phases. Every phase below has an implementation in this repository; step identifiers such as `p3.designer` in the other documents refer to these phases. What is still missing, unverified or in test mode is listed in `docs/LIMITATIONS.md`, and that file is the best place to find work to pick up. Changes between releases are in `CHANGELOG.md`.

## Phases

| Phase | Name | Outcome | Original estimate |
|---|---|---|---|
| 0 | Foundations and proofs | Services run with one command; five live proofs recorded | 2 to 3 weeks |
| 1 | Living Agency vertical slice | Office v0, Director, two roles, a real handoff, an approval, a saved artifact | 3 to 4 weeks |
| 2 | Clients, knowledge, full engine | Permanent client memory; onboarding; concepts and scripts workflows | 4 to 5 weeks |
| 3 | Creative Studio | Images, rendering, Codex Template Studio, QA, exports | 4 to 5 weeks |
| 4 | Production and calendar | Calendar with contract limits, Producer, human dashboards, client approvals | 3 to 4 weeks |
| 5 | Living Office v1 | Full floor, movement, replay, flow view, polish | 3 to 4 weeks |
| 6 | Publishing, ads, analytics | Adapters with test modes, metrics, ads review, reports | 4 to 6 weeks, gated by platform reviews |
| 7 | Intelligence and learning | Occasion registry, radar, lessons, evals, cost optimization | 3 to 4 weeks |
| 8 | Hardening and release | Security, performance, i18n, operations | 2 to 3 weeks |

## Next

- Prove every live-provider path end to end (agent sessions, Codex, images, publishing adapters) and record the results in `docs/LIMITATIONS.md`.
- Linux render goldens and a CI pipeline that runs the full test suite.
- Native-speaker review of the Kurdish Sorani and Arabic strings.

## Future, not in scope now

- Object storage migration (S3-compatible disk with the same keys).
- Second machine or VPS deployment with session pinning.
- Rive characters with a motion designer.
- Client portal as a separate app.
- WhatsApp client communication.
- Second LLM provider adapter.
- Level 4 autonomy pilot after twelve months of audit logs.

Proposals for new phases or features are welcome as GitHub issues.
