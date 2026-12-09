# Changelog

## 3.2.0 (unreleased)

### Features

* TYPO3 14.3 support. Requires `co-stack/typo3-oauth2-client` `^4.0 || ^5.0`; oauth2_client 5.0 is needed for TYPO3 14.3.
* New per-provider option `linkExistingAdmins` (default off): links an unknown identity of this provider to an existing backend administrator with the same username or email, as before 3.1.2.

### Upgrade notes

* oauth2_client 3.x is no longer supported; projects on it stay on 3.1.2.
* oauth2_client 5.0 changes the redirect URIs: register them at the provider before updating, see the README FAQ "Register Return-URLs".
* With oauth2_client 5.0, duplicate identity rows of one user are no longer merged at login: oauth2_client counts them as one match and logs the user in itself.

## 3.1.2

### Security

* Linking an OAuth2 identity to an existing user at login no longer matches administrators, disabled or expired users, ambiguous matches, frontend users outside the site's `oauth2_storage_pid`, or users while the IdP sends `email_verified` other than `true`. New extension setting `linkExistingUsers` (default on) turns linking at login off.
* Disabled users stay disabled: resolvers no longer set `disable = 0`, and an identity linked to a disabled user cannot log in.
* Frontend identities are scoped to the storage folder. Identity rows are written once per user; existing duplicates are merged at the next login.

### Upgrade notes

* Logins that relied on linking to an admin account, an account in another storage folder or an unverified email now fail with a warning log entry (`OAuth2 login of remote user … denied: <reason>`). Link these users manually or have the IdP send `email_verified`.
* Without an `email_verified` claim (e.g. Microsoft Entra ID) the email is still trusted; set `linkExistingUsers = 0` if users can change their email at the IdP.
* Custom resolvers no longer need to set `disable = 0`. The GitLab resolver drops its `state === 'active'` check; GitLab refuses blocked accounts itself.
