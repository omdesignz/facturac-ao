---
paths:
  - app/Actions/Fortify/GoogleSignIn.php
---

# Fortify

## Keep Google entry bound to the approved client and Fortify challenge
Stage encrypted Google credentials separately from activation. A change to the live client invalidates outstanding sign-ins. For members with MFA, defer linking the Google subject and logging success until Fortify accepts the code. A verified third-party mailbox alone does not establish a first link. Manage access independently of payment permissions.
