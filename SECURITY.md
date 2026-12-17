# Security policy

Orbit Vision OS holds client data and drives AI agents that can call tools, so security reports
are taken seriously.

## Reporting a vulnerability

Please **do not open a public issue**. Report privately through the repository's
**Security → Report a vulnerability** form (GitHub private vulnerability reporting). Include:

- what an attacker can do, and against which component (Laravel API, agent service, render
  service, templates repository, frontend);
- steps or a proof of concept;
- the commit you tested.

You will get an acknowledgement within a week. Fixes are released as soon as they are ready, and
you will be credited unless you ask not to be.

## Supported versions

Only the latest commit on `main` receives security fixes while the project is in alpha.

## Scope

Of particular interest:

- one client's data becoming visible to another (row-level security, capability tokens, scopes);
- an agent tool doing something its role or step is not allowed to (policy gate bypass);
- prompt injection from web pages, documents or client input that leads to an action, not just
  to text;
- publishing, ad spend or client messages without an approval;
- secrets reaching logs, prompts or tool results;
- render-service isolation (template code, network, file access).

Orbit is designed to run on a single operator's machine. Exposing it to the internet without a
reverse proxy, TLS and hardened settings is out of scope; see `docs/OPERATIONS.md`.
