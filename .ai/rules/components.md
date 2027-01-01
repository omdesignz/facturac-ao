---
paths:
  - 'resources/js/components/**'
---

# Components

## Template transitions require exactly one vnode child
Keep comments outside Headless UI TransitionRoot/TransitionChild when as=template. Vue development builds preserve comment vnodes; a comment beside the actual child makes Headless UI reject ref forwarding and crash the page when the transition becomes visible. WorkSessionTimer regression is covered by tests/work-session-ui.test.mjs at the expiry-warning threshold.

## Use one empty state throughout the web app
Use EmptyState on the surrounding surface in both themes. Use page for a first record, panel for reports or filtered collections, and inline for compact nested lists. Preserve meaningful comparison data when the current period is empty and offer a next step only when it is available.

## Keep incoming notification previews read-only
Seed the bell silently on first load and after a user or company change. Refresh only in a visible authorised tab with the matching context. Dismissing or timing out a toast must leave read_at unchanged. Only an explicit open uses notifications.read.
