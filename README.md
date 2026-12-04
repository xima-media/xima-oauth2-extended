# XIMA OAuth2 Extended

TYPO3 extension that extends the functionality
of [waldhacker/ext-oauth2-client](https://packagist.org/packages/co-stack/typo3-oauth2-client) for on-the-fly user creation.

## New resource provider

* `MicrosoftResourceProvider`
* `AuthentikResourceProvider`

## TYPO3 user creation

To create frontend or backend users from OAuth2 authentication, you can create
your own ResourceResolver by implementing the `ResourceResolverInterface` and
register it in the extension configuration:

```php

'EXTENSIONS' => [
    // your existing configuration of waldhacker/ext-oauth2-client
    'oauth2_client' => [
        'providers' => [
            'yourProviderId' => [
                'description' => 'Your provider',
                'implementationClassName' => 'Xima\XimaOauth2Extended\ResourceProvider\MicrosoftResourceProvider',
                ...
            ],
            'secondProviderId' => [
                'description' => 'Another provider'
                ...
            ]
        ]
    ],

    'xima_oauth2_extended' => [
        'oauth2_client_providers' => [
            // provider of waldhacker/ext-oauth2-client you want to extend
            'yourProviderId' => [
                'resolverClassName' => \Xima\XimaOauth2Extended\ResourceResolver\MicrosoftResourceResolver::class,
                'createBackendUser' => true,
                'createFrontendUser' => false,
                'defaultBackendUsergroup' => '1,3',
                'defaultFrontendUsergroup' => '',
                'imageStorageBackendIdentifier' => '1:/user_upload/oauth',
            ],
            'secondProviderId' => [
                'resolverClassName' => \Xima\XimaOauth2Extended\ResourceResolver\GenericResourceResolver::class,
                'createBackendUser' => true,
                'createFrontendUser' => true,
                'defaultBackendUsergroup' => '',
                'defaultFrontendUsergroup' => '',
            ],
        ],
    ],
]
```

## Available resource resolver

This TYPO3 extension provides a resource resolver to facilitate the creation and
updating of TYPO3 users through OAuth2 login. The resource resolver serves as a
mapping tool for data retrieval from various OAuth resources. While the default
resolver, GenericResolver, covers most OAuth endpoints, each endpoint's unique
API for extended user information might require specific handling, leading to
variations in features.

| Resolver                  | User Creation | Profile picture | Group Creation |
|---------------------------|:-------------:|:---------------:|:--------------:|
| GenericResourceResolver   |       ✅       |       🚫        |       🚫       |
| MicrosoftResourceResolver |       ✅       |   ✅ (BE only)   |  ✅ (BE only)   |
| AuthentikResourceResolver |       ✅       |   ✅ (BE only)   | ✅ (BE only, opt-in) |
| GitlabResourceResolver    |       ✅       |       🚫        |       🚫       |

## Extended resource resolver options

The extension provides customizable options to tailor the resolver's behavior:

| Option                           | Description                                                                                           | Default                          |
|----------------------------------|-------------------------------------------------------------------------------------------------------|----------------------------------|
| `resolverClassName`              | Class name of the resource resolver. See above for list of available resolver                         | `GenericResourceResolver::class` |
| `createBackendUser`              | If set, create a new TYPO3 backend user if no existing user is authenticated                          | `false`                          |
| `createFrontendUser`             | If set, create a new TYPO3 frontend user if no existing user is authenticated                         | `false`                          |
| `defaultBackendUsergroup`        | List of be_group UIDs the created user will be assigned to                                            | ` `                              |
| `defaultFrontendUsergroup`       | List of fe_group UIDs the created user will be assigned to                                            | ` `                              |
| `createBackendUsergroups`        | If set, create backend user groups based on those of the remote user                                  | `false`                          |
| `createFrontendUsergroups`       | If set, create frontend user groups based on those of the remote user                                 | `false`                          |
| `requireBackendUsergroup`        | If set, require the remote user to be in at least one user group with matching `oauth2_id`            | `false`                          |
| `requireFrontendUsergroup`       | If set, require the remote user to be in at least one user group with matching `oauth2_id`            | `false`                          |
| `imageStorageBackendIdentifier`  | Storage identifier for downloaded backend user profile images                                         | `1:/user_upload/oauth`           |
| `imageStorageFrontendIdentifier` | Storage identifier for downloaded frontend user profile images                                        | `1:/user_upload/oauth`           |
| `defaultBackendLanguage`         | Language identifier for created backend users                                                         | `default`                        |
| `defaultBackendAdminGroups`      | Comma separated list of remote `oauth2_id`s that will become Admin during login. Special value `all`. | ` `                              |
| `trustEmailForLinking`           | Link existing users at login even if the IdP sends no `email_verified` claim. PHP `true` only         | `false`                          |
| `enableGroupsClaim`              | `AuthentikResourceResolver`: read the remote groups from the `groupsClaim` claim. PHP `true` only     | `false`                          |
| `groupsClaim`                    | `AuthentikResourceResolver`: name of the claim with the list of group names                           | `groups`                         |

> [!WARNING]
> `defaultBackendAdminGroups = all` makes **every** backend user who logs in through this provider an administrator, including users created at their first login. Prefer a dedicated remote group.

## Linking existing users

If no TYPO3 user is linked to the OAuth2 identity yet, the extension links it to an existing user with the same username or email (extension setting `linkExistingUsers`, enabled by default). It never links:

* administrators (backend),
* disabled or expired users,
* frontend users outside the site's `oauth2_storage_pid`,
* any user while the IdP marks the email as unverified (`email_verified` claim present and not `true`),
* any user if the IdP sends no `email_verified` claim, unless the provider sets `trustEmailForLinking`,
* any user if more than one user matches.

A denied login writes a warning log entry with the provider and the reason. It never falls back to creating a new user. Identities that are already linked keep working, whatever these settings say. Disabled users stay disabled: an identity linked to a disabled user cannot log in.

Microsoft Entra ID sends no `email_verified` claim, and its `email` claim can be changed by users. Keep `trustEmailForLinking` off for Entra. Only trust a provider whose email claim is authoritative, e.g. an authentik instance you control that only allows verified addresses. An explicit `email_verified: false` always denies, even for a trusted provider.

```php
$GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['xima_oauth2_extended']['oauth2_client_providers']['authentik']['trustEmailForLinking'] = true;

// Turn off linking at login for all providers
$GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['xima_oauth2_extended']['linkExistingUsers'] = false;
```

### Linking an account yourself

Users of untrusted providers and administrators link their account once themselves:

1. Log in with the TYPO3 username and password.
2. Backend: open the user settings and click "Manage providers". Frontend: open the page with the "Manage OAuth2 providers" plugin of oauth2_client.
3. Add the provider and log in at the IdP.
4. From now on, the OAuth2 login reaches the same account.

This needs a working TYPO3 password. Users without one go through the normal password recovery first.

## Groups from authentik

`AuthentikResourceResolver` maps the groups of the `groups` claim to TYPO3 groups if the provider opts in. Without `enableGroupsClaim`, the claim is ignored, even if authentik sends it.

```php
'xima_oauth2_extended' => [
    'oauth2_client_providers' => [
        'authentik' => [
            'resolverClassName' => \Xima\XimaOauth2Extended\ResourceResolver\AuthentikResourceResolver::class,
            'enableGroupsClaim' => true,
            'groupsClaim' => 'groups',
            'createBackendUser' => true,
            'requireBackendUsergroup' => true,
            'defaultBackendAdminGroups' => 'typo3-admins',
        ],
    ],
],
```

1. In authentik, make the provider emit the group names in the `groups` claim. authentik's default `profile` scope mapping already does; a custom scope mapping can emit something else (then set `groupsClaim`).
2. In TYPO3, set the field "OAuth2 ID" (`oauth2_id`) of each backend group to the exact group name authentik emits.

At every backend login, the user's groups with an `oauth2_id` are replaced by the mapped remote groups; groups without `oauth2_id` stay. `createBackendUsergroups` creates missing groups, `requireBackendUsergroup` refuses to create users without a mapped group (it does not stop users that already exist or are linked), and `defaultBackendAdminGroups` grants admin rights to members of the listed groups. A claim that is not a list of non-empty strings maps no groups and writes a warning log entry.

## Sudo mode

OAuth2-linked users don't know their random TYPO3 password, so they skip sudo mode when changing their own password. OAuth2-linked administrators skip sudo mode for every action. Turn the latter off with the extension setting `skipSudoModeForAdmins`:

```php
$GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['xima_oauth2_extended']['skipSudoModeForAdmins'] = false;
```

## Upgrading to 4.0

* Requires `co-stack/typo3-oauth2-client` `^5.0` and TYPO3 13.4 or 14.3. TYPO3 12.4 projects stay on 3.1.
* Run `extension:setup`; it adds the setting `skipSudoModeForAdmins` (default on, same behaviour as before).
* oauth2_client now writes all identity rows. Custom code that called `persistIdentityForUser()` uses `\Waldhacker\Oauth2Client\Identity\IdentityService::link()` instead.
* **Linking at login without `email_verified` stops.** Existing links keep working, and IdPs that send `email_verified: true` link as before. Users whose IdP sends no `email_verified` claim are no longer linked to an existing account at their first OAuth2 login. This affects every **Microsoft Entra ID** provider. Before deploying, list the users of such providers that are not linked yet. Either they link their account themselves after a password login (see above), or, for a provider whose email claim you trust, set `trustEmailForLinking = true`. There is no automatic migration.
* Groups from the authentik `groups` claim are only mapped with `enableGroupsClaim = true`.

## FAQ

<details>
<summary>
Register Return-URLs
</summary>

The return URLs (redirect URIs) come from oauth2_client. Since oauth2_client 5.0 they have no query string and are the same for every provider, see [Redirect URIs](https://github.com/xima-media/typo3-oauth2-client/blob/feature/v14/Documentation/Configuration/Index.rst#redirect-uris). With oauth2_client 5.0 installed, list the URIs to register:

```
vendor/bin/typo3 oauth2:provider:check --base-url=https://domain.de
```

Register them at the provider before updating to oauth2_client 5.0 (on 4.x, take them from the linked docs). Keep the old ones until the update is deployed.

With oauth2_client 4.x the backend login return URL looks like this:

```
https://domain.de/typo3/login?loginProvider=1616569531&oauth2-provider=yourProviderId&login_status=login&commandLI=attempt
```

Replace `domain.de` and `yourProviderId` with your data!
</details>

<details>
<summary>
Login not working
</summary>

Make sure `cookieSameSite` is set to `lax`.

```php
$GLOBALS['TYPO3_CONF_VARS']['BE']['cookieSameSite'] = 'lax';
$GLOBALS['TYPO3_CONF_VARS']['FE']['cookieSameSite'] = 'lax';
```

</details>

<details>
<summary>
Order of login provider
</summary>

To change the order of provider displayed at the `/typo3` login page (OAuth
login over classic username/password), use the following snippet:

```php
$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['backend']['loginProviders']['1616569531']['sorting'] = 75;
```

</details>

## Development

The DDEV project runs TYPO3 with [navikt/mock-oauth2-server](https://github.com/navikt/mock-oauth2-server) as identity provider and Playwright for end-to-end tests:

```bash
ddev start
ddev init-typo3
ddev playwright test
ddev composer test:functional
```

`ddev init-typo3` resets the database and fixtures. The mock personas live in `Tests/Fixtures/MockOAuth2/config.json`.
