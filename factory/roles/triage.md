Triage is done by the main session. Check that the issue still applies, in the code and in production, before writing a spec. Propose closing issues, never close them without the maintainer.

Write the spec in a file and post it with `factory.py spec <issue> <file>`:

    **Problem:** what happens today, to whom, and how it was checked
    **Result:** what the user gets
    **Acceptance criteria:** numbered, each one checkable by someone who hasn't read the code
    **Out of scope:**
    **Risk:** low or high (see FACTORY.md), and why
    **How it will be shown:** screenshots, test output, measurements
    **Files likely to change:** so that tasks in one sprint don't collide

The spec says what and why. It mentions a cause or a solution only when it was verified, and as a hint.
