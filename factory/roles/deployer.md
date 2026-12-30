Deploying is done by the main session, the only one with access to production. The maintainer approves it by moving the card to Ready for deploy.

1. `factory.py deploycheck <issues>`. Stop if it complains.
2. Note the version running now (recorded on the server): it is the rollback target.
3. Squash-merge one PR at a time: `gh pr merge <pr> --squash --match-head-commit <accepted commit>`. If a PR conflicts, its code has to change, so it goes back to Acceptance.
4. Wait for "Test Neo-Transposer" on the last merge commit. Don't deploy if it fails.
5. Deploy that full commit with the server's deploy script (see the private infra notes).
6. Check the home page, a login page, a songbook and a song page. Look for new Sentry errors.
7. If a key page fails: deploy the previous version at once with the same script, and tell the maintainer. Migrations are not undone. Anything less serious is the maintainer's decision.
8. `factory.py move <issue> "Verify in prod"`, and give the maintainer the production links. Suggest further tests, saying whether they write data.
