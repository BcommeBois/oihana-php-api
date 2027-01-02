# Changelog

All notable changes to **oihana/php-api** are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Security

- **The live test commands ask for their tokens, without showing them** (2027-01-01) — a token had to be written on the command line,
  where the terminal shows it, its history keeps it, and a copy of the output carries it away. Leave `--token` out : the command asks.
  - `ApiClientTrait::buildApiClient()` asks for the access token, then for the second one on a command that has `--target-token`.
    Enter goes without the second. The address of the API is written first : the question tells which server the token is for.
  - `--token` and `--target-token` still work, with a line that reminds what the terminal has shown.
  - The token of `buildBearerClient()` is a `#[SensitiveParameter]` : the traces of PHP leave it out.
  - After a `401`, the message says to run the command again, no longer to write the token after `--token`.

  ⚠️ A command launched with nobody at the keyboard needs `-n` : without a token it then stops, as before, instead of asking. Needs
  `askSecret()` of `oihana/php-commands`.
- **`command:auth:superadmin:delete` asks for the token of who deletes** (2027-01-01) — it was read from `SUPERADMIN_ACTOR_TOKEN` only,
  and the line that sets the variable stays in the history of the shell. Without the variable, the command now asks for the token, and
  shows nothing of it. The variable still serves a script, and nothing is then asked. No token is read from the command line.
- **The sessions of everyone can be closed by a route** (2027-01-01) — after an incident, `command:auth:sessions:revoke:all` asked
  for an access to the server. `SessionsController::deleteAll()`, for `DELETE /sessions`, does it from an application.
  - Every session is closed, those of the highest accounts included, and the access tokens issued until now are refused. The
    caller keeps the session they use, and loses their other ones.
  - The body holds `{ "confirmation" : "REVOKE-ALL" }`. Without it, `400` `confirmation_required`, and nothing is closed.
  - The base is written first, in one query, then Zitadel is told, session by session, for twenty seconds at most. The answer tells
    how many sessions were closed (`revoked`), and how many are still open in Zitadel (`zitadelFailed`) : the API refuses these
    too.
  - `SessionsClosedAlerter` tells the team by email : who did it, when, and what to do when it was not expected.
  - `SessionsCloser` holds the closing, for the route and for the command. The command still spares the superadmins. The sessions
    it closes now stay in the base : they kept their date of expiration, at which the base removed them, and the reason of the
    closing with them. A session already gone from Zitadel no longer counts as a failure.

  ⚠️ Nothing changes without the options `CLOSER` and `ALERTER` of `SessionsController`, and a route. The route is for a permission
  of its own, that few people hold.
- **The level of an account protects its permissions, its identities and what its services hold** (2026-12-31) — the rule already
  held the roles of an account and its services. It holds what is given to them too.
  - `AuthEdgesController::SOURCE` tells what an edge starts from, whose level is compared before the edge is written or removed :
    `SOURCE_ACCOUNT` (the account), `SOURCE_SERVICE` (its owner) or `SOURCE_ROLE` (the role itself). The first two answer `403`
    `level_hierarchy_violation`, the last one `403` `role_level_too_high`, as the change of the role does : the same level stays
    allowed.
  - `UserIdentitiesController` compares the level of the account, without an option. The accounts are read in the model of the
    source, or in `USERS_MODEL`.
  - Everyone keeps what is their own in hand. A service without an owner, or whose owner is gone, is not judged.
  - An unknown source, or a source without the models its comparison needs, throws an `InvalidArgumentException` when the
    controller is built.

  ⚠️ An application sets `SOURCE` in the definitions of its edges : without it, nothing changes for them, except in the mode
  `role_level`, whose source was already compared. Two people of the same level no longer change the identities of each other.
- **A right taken back during a request is refused to the next one** (2026-12-31) — `MemcachedEnforcer` reads the policy once per
  request, and keeps each decision under the version of the policy. When a right changed in the middle of a request, the
  decisions that followed were computed on the former policy and kept under the new version : they were served for five minutes.
  - A decision is kept only when its version is the one the policy was loaded with. The running request ends with the policy it
    read, and the next one reads the new policy. A right just given is no longer refused either.
  - A class that extends `MemcachedEnforcer` : `key()` and `store()`, protected, receive the version, and `$loadedVersion`
    replaces `$loaded`.
- **Slim 4.16.3 is required** (2026-12-31) — `slim/slim` `^4.16.3` closes a second memory exhaustion in the reading of an XML
  body, through the default attributes of a DTD (GHSA-h797-3cr3-pc3x). 4.16.2 closed the one of the entities only.
  `applicationMiddlewares()` adds `BodyParsingMiddleware`, so every route reads such a body. No code changes.
- **The level of an account protects its roles and its services too** (2026-12-31) — a caller changes an account only when their
  level is above that of the account. What belongs to the account did not follow the rule everywhere.
  - Giving a role to an account, or taking one back (`AuthEdgesController`, mode `role_level`), compared the level of the role
    only. The level of the account is compared too.
  - Renewing the key of a service, changing it or deleting it (`ServicesController`) compares the level of its owner, as its
    creation did. When several services are deleted at once, one out of reach refuses them all.
  - The refusal is the one of the accounts : `403` `level_hierarchy_violation`, with `actor_level` and `target_level`. Nothing is
    written, and Zitadel is not asked.
  - Everyone keeps their own roles and services in hand, whatever their level. A service without an owner, or whose owner is
    gone, is not judged.
  - `LevelHierarchyGuardTrait::ensureAccountHierarchy()` holds the rule.

  ⚠️ Two people of the same level no longer change the roles or the services of each other : somebody above them does it, or the
  owner of the service, from their own space.
- **Renewing the key of a service leaves one key that works** (2026-12-31) — a key of Zitadel has no end date, and two cases left
  one behind, that no later renewal removed. Two renewals at the same moment made two keys, and the row of the service knew only
  the second. A former key that Zitadel failed to delete was only told in the log.
  - The new key is recorded only while the row still holds the key that was read. Otherwise it is deleted, and the answer is
    `409` `service_key_changed` (`ApiReason::SERVICE_KEY_CHANGED`) : the key of the other renewal is the one that works.
  - Every key Zitadel listed before the new one is deleted, not only the one of the row : a key left behind goes at the next
    renewal. When the list cannot be read, the key of the row is deleted, as before.
  - The answer tells it : `previousKeyRevoked` is `false` when a former key still works, or when Zitadel refused the list and one
    may still work.
  - A write whose answer was lost is read again : the key is served when the row holds it. It was deleted, and the row kept a key
    that no longer existed.

  ⚠️ A key made by hand, in the console of Zitadel, for the account of a service is deleted too at the next renewal. Needs
  `ZitadelClient::listUserKeys()` of `oihana/php-zitadel`.
- **An ended invitation or password reset can be removed** (2026-12-29) — both hold an email address, and were kept for ever.
  `AuthIndexesCommand::PURGE_AFTER` gives the days each one is kept once it has ended (`endTime`), and ArangoDB removes it, by a
  TTL index `auth:indexes` creates.
  - Without it, or with `0`, nothing is removed, as before.
  - When the number of days changes, the former index is dropped first : ArangoDB refuses a second one. It is dropped too when
    nothing is to be removed any more.
  - `auth:invitations:resync` keeps the status of a user whose invitation is gone. It wrote `none`, as if the user had never been
    invited. `pending` becomes `expired`.

  ⚠️ The first run with a number of days removes what ended before it. A link opened after its removal is told `not_found`, no
  longer `expired` : both answer `410`.
- **The log no longer tells whole email addresses, nor an old audit log what Zitadel said** (2026-12-29) — the creation of a user
  wrote the address in three messages of the log : it is now `a•••@example.com`. `auth:audit:anonymize` clears `zitadelMessage`,
  a free text that may name the person, with the rest.
- **Changing a password closes the other sessions at once** (2026-12-29) — `POST /me/password` left it to the webhook Zitadel
  calls after the change. When the webhook did not arrive, whoever used the account elsewhere stayed connected, and nothing told
  it. `MePasswordController` now closes them itself once Zitadel accepted the new password, as `POST /password-reset/confirm`
  does.
  - The session that asked for the change stays open. A request that names no session closes them all, as the webhook does.
  - A failure to close them is logged, and the answer stays `204` : the password is changed.
  - The webhook does the same work again, and stays the only one for a password changed elsewhere, in the console of Zitadel for
    instance. It still sends the email.

  ⚠️ The definition of the controller has to give `SESSIONS_MODEL` and `USERS_MODEL`. Without both, the sessions are left to the
  webhook, as before.
- **An anonymized session or audit log no longer leads back to its account** (2026-12-29) — `identifier` was replaced by a
  hash, `md5( 'anonymized:' + identifier )`. Whoever holds the list of the accounts computes the hash of each one, and finds
  the name again. A session also kept the key of the account, `userId`, beside the same hash.
  - `auth:sessions:anonymize` and the deletion of an account clear `identifier` and `userId`. Both write what the new
    `anonymizedSession()` says, instead of two copies of the rule.
  - `auth:audit:anonymize` clears `identifier`. The key of an account leaves `path`, where `/users/42/roles/7` becomes
    `/users/*/roles/7`, and `resourceId` when the audit log is about an account. The other resources keep their key.
  - `maskResourceKey()` hides, in a path, the key that follows the name of a resource.
  - A session anonymized the former way is taken again by the next `auth:sessions:anonymize`, which clears what it kept. An
    audit log already anonymized keeps its hash.
  - `auth:test:sessions:anonymize`, `auth:test:audit:anonymize` and `auth:test:users` check it.

  ⚠️ What is cleared does not come back : `--dry-run` tells how many sessions will be taken. An anonymized session no longer
  answers to its account, so `GET /me/sessions` and `GET /users/{id}/sessions` stop listing it. A client that told an
  anonymized audit log by the shape of its hash has to look for a missing `identifier` instead.
- **What was sent may leave the audit logs before the rest** (2026-12-29) — an audit log holds a copy of the body of each
  write, `object` : names, emails, texts. It stayed until the anonymization. `auth:audit:anonymize` now clears it alone, after
  its own number of days : who did what, on which resource and when stays.
  - `AuthAuditAnonymizeCommand::OBJECT_AFTER`, `objectAfter`, gives the number of days, and `--object-days` overrides it for one
    run. Without it, or with `0`, nothing changes.
  - The trace of a command keeps its own : it tells a setting of the server, or a permission given to a role.
  - `--dry-run` tells how many would lose theirs.

  ⚠️ What is cleared does not come back.
- **The body of a refused write is not kept** (2026-12-29) — `AuditLog` wrote it with the refusal, though nothing had been
  written. Who, what and when stay.
- **One reads what they sent in their own activities, even when the model keeps it for a permission** (2026-12-29) —
  `MeActivitiesController` reads without the authorizer. A model of the audit logs may then set `Field::REQUIRES` on `object`,
  which closes it everywhere else.
- `auth:test:audit:anonymize` gives both thresholds to the real command, so that no real audit log loses its body
  (2026-12-29).
- **Forcing the password reset of another user asks for a higher level** (2026-12-27) — `POST /users/{id}/password-reset`
  looked at the permission only : an administrator could send a reset mail to a superadmin, whose account the API refuses to
  let them change. The route now applies the rule of the levels, as the change of the account, of its email and of its photo.
  - A target of an equal or higher level is refused : `403`, reason `level_hierarchy_violation`, with `actor_level` and
    `target_level`. The identity provider is not called, nothing is kept, no mail leaves.
  - A caller still resets their own password by this route.

  ⚠️ Two users of the same level no longer force it for each other. The public `POST /password-reset` stays open to each.
- **A SVG that carries code no longer enters the media library** (2026-12-25) — a SVG is a text a browser may run. A
  catalogue that names `image/svg+xml` took any of them, without looking into it. `MediaRecorder` now reads a SVG with
  `getSvgThreats()` of `oihana/php-files`, and refuses one that does more than draw : a script, an attribute `on…`, an address
  that leaves the file… Every file goes through it : sent to `/medias`, sent through a property, or received by a share link.
  - `MediaRejection::UNSAFE_SVG`, `unsafeSvg`, answers `422`. The answer lists what was found under `threats`
    (`MediaRecorder::THREATS`), values of `SvgThreat`, so that the sender corrects the file in one go.
  - A file received by a share link is refused with the same reason, even when the antivirus calls it clean.
  - The answer to a file sent now gives the details of its refusal, as the answer to a move already does.
  - The file is never changed, and a SVG that only draws enters as before.

  ⚠️ A SVG already in the media library stays there : the diagnosis reports it, see below.
- **The diagnosis of the media library reports a SVG that is not safe** (2026-12-25) — a SVG that entered before the way in
  looked into it is still served. `MediaDoctor` now reads every SVG again, except those of the trash, and
  `command:medias:doctor` names each record with what was found : `SVGs that are not safe : 1`. It is an alert, so the command
  ends on a failure until the media is thrown away. The file is neither changed nor removed.
  - `MediaDiagnosis::$unsafe` lists them, `FileIssue::$threats` tells why, with the values of `SvgThreat`.
- **A SVG that is not safe no longer moves to another catalogue** (2026-12-25) — a move decided with the record alone : a SVG
  that entered before the way in looked into it could go from a private catalogue to a public one. `MediaMover` now reads the
  SVG again, once every other check passed, and refuses the move with `unsafeSvg` and its `threats`, as a sending. A SVG whose
  file is missing does not move either : it is `unreadable`.
  - Two functions hold what the way in, the diagnosis and the move share : `mediaSvgThreats()` reads a SVG of a storage,
    `mediaAssertSafeSvg()` refuses it.

  ⚠️ `MediaMover` reads the SVGs only when it is given its new argument, `storages` : add it to its definition.
- **A SVG that is not safe is not published** (2026-12-25) — a SVG that entered before the way in looked into it could still
  be published, and then read by anyone. `PATCH /medias/{id}` with `published` on `true` now reads it again, and answers `422`,
  reason `unsafeSvg`, with its `threats`. Nothing of the body is written.
  - A SVG already published stays so, and the diagnosis reports it : a rule that comes after never takes back what is there.
  - `mediaAssertSafeRecord()` refuses a media of the library whose file is a SVG that is not safe. The move uses it too.
- **The log no longer holds the address of who receives a mail** (2026-12-21) — `MailerService` wrote the whole address and
  the subject of every mail it sent, and a subject may name a person or a folder. The address is now partly hidden
  (`a•••@example.com`), and the subject is left out : a line still tells that a mail left, when and with which template.
  - `maskEmailsIn()` hides the addresses a text holds. The senders of mails pass it the error of the mail server, which often
    repeats the address of the recipient ; the error they receive does not change.

  ⚠️ A search in the log by whole address no longer finds a mail. The log files already written keep theirs until they are
  removed.
- **The `Referrer-Policy` a controller sets is kept** (2026-12-21) — `SecurityHeaders`, the outermost middleware, wrote its
  own value over it : the visitor of a share link was answered `strict-origin-when-cross-origin` where
  `MediaSharePublicController` asks for `no-referrer`. The middleware now gives its value to a response that holds none ; the
  other headers are unchanged.
- **A server error on an ignored route no longer writes its address in the log** (2026-12-21) — `LogStatus` leaves the
  routes of `ignoreRoutes` out, but wrote the whole address of a `5xx`. An address may hold a secret, as the token of a
  share link : the line now gives the pattern of the route, `GET 503 /links/{token}`.
- **A cached table of routes never serves other routes than its own** (2026-12-21) — Slim numbers the routes in the order
  they are registered, keeps only these numbers in its cache file, and reads that file without checking that it goes with
  the routes. After a change of the routes, or when one of them failed to build, an address was answered by the controller
  of **another** route, while `Authorized` still checked the rights on the address asked. `initRoutes()` now names the file
  after the fingerprint of the routes it has just built : `cache/routes.php` gives `cache/routes.<fingerprint>.php`. Two
  new functions :
  - `routesFingerprint()` : the methods, the address, the number and the order of every route, and the base path ;
  - `cacheRoutes()` : writes the table when it is missing, aside then put in place at once — a request that read it while it
    was being written got a `500` —, and gives it to the collector.

  The tables of the former routes stay in the directory : a deployment removes `routes.*.php`, and the former `routes.php`.
  A route registered after `initRoutes()` is not in the table, and answers `404`.
  ⚠️ The `$cache` of `initRoutes()` is `null` by default, no table kept, where it was `routes.php` in the current directory.
  `auth:routes:dump`, `auth:generate:permissions` and `auth:test:service:probe` no longer remove the table of the API :
  they never read it. `nikic/fast-route`, which Slim already installs, is now required by name.
- **The permissions of the `superadmin` role are not taken away through the API** (2026-12-19) —
  `AuthEdgesController::PROTECT_SUPERADMIN_ROLE` (`false` by default) : set, `DELETE` refuses an edge whose source
  is the `superadmin` role, `403` with the reason `superadmin_immutable_via_api`, whatever the permissions of the
  caller. Casbin grants that role nothing by itself : a permission removed through the API was really lost, and could
  not always be given back — giving a permission asks to hold it, so a removed `roles.permissions:create` was beyond
  the reach of the API. The console puts them back. Meant for the edges role → permission only : the same class serves
  the edges of the policies, the users and the services. Giving a permission to the role, and removing one from any
  other role, are unchanged. A source that cannot be read answers an error, as the guard of the role does.
- **The versions of Slim that close the advisories of December 2026 are required** (2026-12-19) — `slim/slim`
  `^4.16.2` (XML entity expansion in `BodyParsingMiddleware`, GHSA-jjw6-p6v3-7mc7, and the `_METHOD` override that
  skipped the CSRF check, GHSA-w62v-rcw8-mxvw), `slim/psr7` `^1.9.0` (header spoofing through `_` or a leading `http-`,
  `withAddedHeader()` that changed the original, cookie attribute injection) and `slim/csrf` `^1.5.2` (a custom method
  that skipped the token, GHSA-p7vx-gggp-8hm7). `ext-dom` is required : `applicationMiddlewares()` adds
  `BodyParsingMiddleware`, and Slim 4.16.2 needs `dom` to read an XML body — without it, the first XML body is an
  `Error`. No code changes ; an install that would resolve to a vulnerable version now fails instead.

### Added

- **The team is told when a service account is created, renewed or widened, and when an administrator changes address** (2027-01-02) — the
  key of a service opens the API without a password : who created one from a computer left open could come back later, and nobody learnt it.
  The link « forgotten password » goes to the address of the account : who changes it takes the account.
  - `ServiceAlerter`, new, sends an email when a service is created, when its key is renewed, and when it can do more than before : a policy
    or a permission given, an address added or every address accepted, a later end or none, a service active again. What narrows a service, or
    renames it, tells nothing.
  - `EmailChangeAlerter`, new, sends one when a new address is asked for an account that holds a watched role, or is given to one that was
    never activated. An account whose roles cannot be read is told too.
  - `AlertSilence`, new, keeps a burst of gestures from sending a burst of emails : several widenings of a service by the same person send one
    email, for 15 minutes by default, and `0` turns it off. An email that could not leave silences nothing, neither does a Memcached that
    does not answer. A creation, a renewal and a change of address always send theirs.
  - `ServicesController`, `MeServicesController` and `AuthEdgesController` take `SERVICE_ALERTER` ; `UsersEmailController` and
    `MeEmailController` take `EMAIL_CHANGE_ALERTER`.
  - The email leaves after the response, by `SecurityAlertMailer`, and a failure is logged without stopping anything. Each gesture is logged,
    even with the alerts turned off. The key is never read nor written in an email.
  - Nothing changes until an application defines the alerters.
- **A help guide for some profiles of accounts** (2027-01-01) — a guide could be for some roles and some people. A guide for the sellers
  asked for their role, and whoever had this role without being a seller read it too.
  - `PATCH /help/{id}` and `POST /help` take `profiles`, a list of keys sent with `roles` and `users`, fifty at most. An account reads the
    guide when it is of one of its profiles, holds one of its roles, or is named.
  - An account is of a profile when it holds its `role`, and is linked to a person whose `additionalType` is its `expectedType`. This is told
    by what the account holds when it asks : nothing is kept of the profile it was made from. A profile without a role or without a type is
    the one of nobody.
  - An application that does not know `profiles` yet keeps working : it may leave them out of a guide that has none. For a guide that has some,
    the answer is `422`, rather than readers that change without a word.
  - A guide whose profile is removed stays closed. Only who writes is told the profiles, each with its name and its color.
  - `help:export` and `help:import` carry the profiles by their names. Two profiles may have the same name : a guide kept for one of them stays
    out, as it does for a profile that is not there.
  - `audienceProfiles()` tells the profiles of an account. `AudienceRegister::profileNames()` and `sharedNames()` are new.

  Nothing changes until the application gives the model of the profiles to `AudienceRegister` (`profiles`), to the controllers
  (`HelpController::PROFILES_MODEL`) and to `audienceJoins()`, `HelpReader::PROFILE_FIELDS` to the models of the guides, and `profiles` to
  `HelpReader` : `profiles` is refused with `422`. Give them all at once : without the option of the controllers, a guide kept for a profile is
  read by nobody. Needs `HelpGuide::PROFILES` of `oihana/php-schema`.
- **The buttons a help guide shows** (2026-12-31) — a text shows a button of the application, `[Add](#button-basket.add)`. When the
  application lost this button, the guide sent its readers to nothing, and only its own page could tell : the list comes without the texts.
  - `buttons`, the names of the buttons of what is online, each once, in all its languages. They are written with it when it is published :
    a draft changes nothing before, and a guide never published has none. One taken offline keeps those of its last content.
  - `?manage=true` gives them, in the list and with one guide. `filter={"key":"buttons","op":"any.in","val":["basket.old"]}` and
    `facetCounts=buttons` read them too. A reader is told nothing of them, and their filter is refused.
  - The API does not know which buttons exist : the application compares with its own.
  - `getMarkdownButtons()` reads them in a text ; `MarkdownPattern::BUTTON` tells how they are written.

  ⚠️ A guide written before has no `buttons` until it is published again, or until a migration writes them. Needs `HelpGuide::BUTTONS` of
  `oihana/php-schema`.
- **A legal text may be for some people, besides some roles** (2026-12-31) — a text could be for one or several roles, and not for
  somebody in particular. `users` names the accounts, as in a help guide.
  - Somebody a text names reads it, answers to it, is counted and is reminded as those who hold one of its roles. Who is named and holds
    a role counts once.
  - Somebody added after the publication has the text to answer to at once. Somebody taken out has it no more, and what they answered
    stays.
  - `roles` and `users` are sent together, and two empty lists open the text to everybody. `roles` alone is still taken while the text
    names nobody, so an application that does not know the people works as before.
  - A role or a person that does not exist is refused, `422`. A wrong key was accepted, and the text was then for nobody. Only the keys
    that are added are checked.
  - A text whose last role or last person is removed stays for nobody : `restricted` is then `true`, and both lists are empty. Those who
    write the texts read these three fields with `?manage=true` ; a reader is never told them.
  - `LegalDocumentsController` takes the capabilities of its fields : `LegalRegister::AUDIENCE_FIELDS` may need a permission, else `403`.

  It is in service when `LegalRegister` is given an `AudienceRegister` made on the model of the texts, and registered on the one of the
  accounts. Without it, `users` is refused and `roles` is written unchecked, as before.

  ⚠️ `LegalReader` asks who reads by `callable():AudienceMember` where it asked their roles : the parameter `roles` of `document()`,
  `documents()`, `version()` and `versions()` is now `member`. A text takes 50 roles and 200 people at most. The model of the texts needs
  `legalAccountJoins()`, that gives the names of the people.
- **A help guide copied elsewhere keeps its readers** (2026-12-31) — the keys of the roles and of the people are others in another
  installation. A guide kept for some readers would have named somebody else there, or been for everybody.
  - `help:export` writes `restricted = true` and the names of the roles, `roles = [ "admin" ]`, in `guide.toml`. The people are not
    written : the command tells how many stay behind, guide by guide.
  - `help:import` finds the roles by their names. A guide one of whose roles is not here is refused, and the role is named : make it, then
    import again.
  - A guide that was kept for people only enters without a reader, and the command says so. It never opens by itself : somebody chooses its
    readers.
  - The readers of a guide already here stay with `--replace`, and the command tells when they are not as in the folder.
  - A folder that contradicts itself, roles with `restricted = false`, is refused.
  - `AudienceRegister` gives `closed()`, `isRestricted()` and `roleNames()`, `HelpRegister::create()` takes `closed`, and
    `documentNames()` returns the names of some documents by key.

  It is in service when `HelpExporter` is given the `AudienceRegister` that `HelpRegister` has.

  ⚠️ Without it, `help:export` leaves out a guide kept for some readers, and `help:import` refuses it where every guide is for everybody. A
  folder exported before enters as it did.
- **The icons among the words of a help guide are followed** (2026-12-31) — a text may show an icon of the media library in a sentence,
  `[Basket](#icon-100042)`, or in the title of a note, `[Delivery](#note-success-100042)`. Only the images were known : an icon went to
  the trash without a word, and a guide copied elsewhere kept a number that is another media there.
  - The guides hold their icons by a new property of the media library, `icons`, as they hold their images by `medias` : what is online
    and the draft count. Removing one that is used now answers `409`, with the reason `used`.
  - An icon added to a text is checked : `422`, with `property` : `icons`. One that is already in the text never keeps from correcting the
    rest. A guide written before holds its icons from its next writing.
  - `help:export` writes the icons in a directory `icons`, beside `images`, and the text names their files : `[Basket](#icon-basket.svg)`.
    `help:import` records them in their own catalogue, or uses again those it holds, and gives the text their keys. A guide one of whose
    icons is gone is left out and named.
  - `#note-123456` is a color, not an icon.
  - `getMarkdownIcons()` and `replaceMarkdownIcons()` read and change these icons ; `MarkdownPattern::ICON` and `ICON_FILE` tell how they
    are written.

  It is in service when the type of the guides shows the property `icons`, when this property exists in the media library, and when
  `HelpImporter` is given the catalogue of the icons.

  ⚠️ Until then nothing changes in the application, but `help:export` leaves out a guide that shows an icon, rather than carry a wrong
  number. In every case, `help:import` refuses a text that names an icon by its number : export the guide again.
- **A help guide for some readers only** (2026-12-31) — every account read every guide online, those about the administration among them.
  Who writes may now keep a guide for some roles, some people, or both. For anybody else it does not exist : not in the list, the search,
  the counts nor the closest guides, and `404` on its page and its images.
  - `PATCH /help/{id}` and `POST /help` take `roles` and `users`, lists of keys sent together. Two empty lists open the guide to everybody.
    The change is immediate, and has no draft. A key that is added must exist, else `422`.
  - `restricted` is written by the API alone. A guide whose last reader is removed stays closed : it never opens by itself.
  - Only who writes is told `restricted`, `roles` and `users`. A role or an account that is gone is not shown : `restricted` tells whether
    a guide is for everybody, not the length of the lists.
  - Whoever may write reads as the others do without `?manage=true`. A caller without an account, a service for instance, reads what is for
    everybody.
  - `filter` takes `restricted`, `true` or `false`, for everybody : an application that shows the guides of some pages can add those kept
    for the reader. It keeps some of the guides they read already, and does not tell whom each one is for. A guide written before is not
    restricted.
  - `AudienceRegister` checks the readers, and takes an account that is removed out of every list. `AudienceMember`, `audienceCondition()`
    and `audienceJoins()` serve any model that has the same fields, and `getCurrentUserMember()` of `CurrentUserTrait` gives the caller.
  - The media library does not name such a guide to who only reads the guides, even when it is for them.

  Nothing changes until the application gives `audience` to `HelpRegister` and to `HelpReader`, and `audienceJoins()` to the model of the
  guides : `roles` and `users` are refused with `422`, and every guide is for everybody.
  ⚠️ With them, `HelpGuidesController` needs the permission of both fields in its `Capability::FIELDS`. Without it, whoever changes a guide
  chooses its readers. Needs `HelpGuide::RESTRICTED`, `ROLES` and `USERS` of `oihana/php-schema`.
- **Writing to the administrators from an application** (2026-12-31) — somebody who met a problem, had a question, needed an access or saw
  a wrong telephone number left the application to write an email, and forgot half of what the administrator needs. `ContactController`
  answers `POST /contact` : `{ "kind" : "problem" , "message" : "…" , "context" : { "page" : "/customers/1234" } }`.
  - Four kinds : `problem`, `question`, `access`, `data`. Each has its subject, and may have its own recipients. The answer is `204` once
    the mail server took the message.
  - **Nobody chooses who receives it, nor signs with another name** : the recipients come from the configuration, the name and the address
    from the account. An answer goes to the person who wrote. A field that is not expected is refused, and so is a page of another site.
  - An image may be joined, in a `multipart/form-data` form, under `file` : a PNG, a JPEG or a WebP, 1.5 MiB at most. Its type is read in
    its content, and the antivirus must have read it whole. It is then turned upright, made smaller, written again as a JPEG without the
    position nor the date a camera leaves, and named after the moment and the page. An image refused keeps the message from leaving.
  - A person writes five messages an hour (`429`). `503` `contact_unavailable` tells that nobody receives them, `502` `email_not_sent` that
    the mail did not leave.
  - Nothing is kept, neither the message nor the image.

  An application declares `ContactInput`, `ContactImage`, `ContactMailer` and `ContactController`, writes the template `contact`, and leaves
  `message` and `context` out of its log. The image needs `ext-imagick`.
- **A mail to several people, with an address for the answers and files** (2026-12-31) — `MailerService::sendTemplate()` takes a list of
  addresses, `replyTo`, `replyToName` and `attachments`. All are optional : the mails sent until now do not change.
- **The searches that no help guide answers** (2026-12-31) — somebody searched the help, found nothing, and nobody else knew : nothing told
  which guide to write next. The API now counts these searches, for those who write the guides.
  - `POST /help/searches`, with `{ "search" : "redo an invoice" }` : the application tells a search once the person stops typing. The
    guides are searched again, and it counts when none has all the words. The answer is `204`, whether it counts or not.
  - `GET /help/searches` : the words, how many times, and the last day, the most searched first. `DELETE /help/searches/{id}` removes one,
    once its guide is written.
  - The same words make one line, and nothing tells who searched, nor at what time. A line is shown from three searches on. A search with
    an `@`, or with four digits or more, is not kept.
  - A line is forgotten 90 days after its last search, and there are 1,000 at most : the least searched leaves first.
  - No guide can be named `searches` any more.

  An application declares `HelpUnansweredSearches` and `HelpSearchesController`, their collection with a TTL index on `expiresAt`, and
  leaves `POST /help/searches` out of its log, which would tell who searched. It needs `HelpUnansweredSearch`, of `oihana/php-schema`.
- **The closest help guides, when none has all the words** (2026-12-31) — « add a user » found nothing where the guide says « create an
  account » : every word is needed. `GET /help?search=` now offers the guides that have the most words, and the answer holds
  `closest: true`, for the application to say that they may be off the subject.
  - A guide needs half of the words at least, and three guides are offered at most. `total` and `facets` count them alone.
  - A search that finds a guide with all the words is as before, and so is a search of one word.
  - Who writes, with `?manage=true`, is offered nothing : they look for a guide they know.

  It needs `Arango::SEARCH_WORDS`, of `oihana/php-arango`.
- **A translation of a help guide that did not follow is told** (2026-12-30) — a guide was corrected in the first language of the
  application, and nothing told that the others still said what it said before. `outdated` names them.
  - Publishing fills it : a language enters when the title, the sentence or the content is corrected in the first one, and not in it. It
    leaves once it is corrected too. A language that is new is not behind, and the other words do not count. Nothing is ever refused
    for it.
  - `PATCH /help/{id}` with `{ "outdated" : [] }` tells that the translations are right as they are. It takes the translations that are
    published, and refuses any other language with `422`.
  - It is given with `?manage=true` alone, where `filter` and `facetCounts` take it. The readers never see it.
  - A guide published before has none until it is published again.
- **The help guides are sorted by the date they were published** (2026-12-30) — `GET /help?manage=true&sort=datePublished` gives the
  oldest ones first, and those that never were last.
- **The help guides of a folder brought in** (2026-12-30) — the folder `HelpExportCommand` writes, or one written by hand, enters another
  installation with `HelpImportCommand`.
  - `command:help:import <folder> [--yes] [--replace]` : without `--yes`, everything is checked and nothing is written. The application
    gives it a `HelpImporter`, and the model of the audit.
  - A guide enters as a draft, without an author, after the guides of its subject and in the order they had. Nothing is published.
  - A guide already there stays as it is. `--replace` gives it a draft, unless somebody is correcting it ; what is online, its subject,
    its color and its pages stay, and the command names those that are not as in the folder.
  - The texts pass the checks of `POST /help`, the images those of their catalogue. All the images of a guide are checked before the
    first one is recorded : a guide refused leaves none behind. It is named with its reason, the others enter, and the command ends in
    error.
  - An import that writes leaves one trace in the audit, `help.import`, opened before the first guide : who ran it, the folder, and the
    guides by outcome. `AuditResource::HELP` names the resource.
  - `HelpMedias::max()` tells how many images a guide shows at most.
- **The help guides written in a folder** (2026-12-30) — a guide written in an installation could only be written again in another one,
  image after image. `HelpExportCommand` writes the guides in a folder : one directory for each, with `guide.toml`, a Markdown file by
  language and its images, that any viewer opens and that can be written by hand.
  - `command:help:export <folder> [--guide <name>]…` : nothing may be there already. The application gives it a `HelpExporter`.
  - What changes from an installation to another is told otherwise : the subject by its name, the images by their files,
    `![The basket](images/basket.png)`. A file takes the name of its media, or the description of the image.
  - A guide online is written as it is online, and the ones whose draft stays behind are named. A guide that is not is written with its
    draft.
  - A guide whose subject or whose image is gone is left out and named, the others are written, and the command ends in error.
  - The folder is read by the account that writes it, and by no other. The author, the dates, the former contents and the icon are not
    written : the icon travels with the export of the media library.
  - `HelpFolder` reads the folder again, and refuses what is not made as it should : a setting misspelled, an image that is not there, a
    media told by its number, a link out of the folder.
  - `replaceMarkdownImages()` gives other addresses to the images of a text.
- **The search of the help guides** (2026-12-30) — `GET /help` gave every guide, whatever somebody was looking for. With `HelpSearch`,
  it takes `search`, `filter`, `facetCounts`, `sort`, `limit` and `offset`.
  - `?search=` forgives the capitals, the accents, one typo from five letters, and takes a part of a word from three. Every word is
    needed, in any order, in the title, the other words, the sentence, the headings or the text. The best guide comes first, 50 a page
    at most. A search holds 100 characters at most, else `400`.
  - The small words of a question are left out (`SmallWords`, French and English) : `how do I make a quote ?` searches `quote`.
    Nothing but small words gives the whole list, and so does a last word that may still become one.
  - What is searched is what is shown : `getMarkdownSteps()` and `getMarkdownText()` read the Markdown without its signs nor the
    addresses of its links.
  - Each guide found has `match` : the heading of the step, an extract without Markdown, and where the words are in it,
    in UTF-16 units. It is `null` when the words are outside the content. `heading` is left out of the JSON before the first heading.
  - A reader searches the language they read, or the first one of the application where a guide is not translated. With
    `?manage=true`, every language and the drafts are searched.
  - Everybody filters by `about` and `places`, and counts them. With `?manage=true`, `status`, `pending`, `inLanguage`, `modified` and
    `modifiedBy` are added. A reader who filters by one of these gets `400`.
  - **A draft never reaches a reader** : they search a model and a View of their own, which hold the text that is online and nothing
    else. A guide taken offline leaves it at once.

  What reads a question and finds its words is not tied to the guides : `SearchQuestion`, `SmallWords` and `SearchMatcher`, in
  `oihana\api\search`, serve any text in Markdown.

  Without `HelpSearch`, the list is as before, and a search or a filter is refused with `400`. The application gives it to `HelpReader`
  and `HelpRegister`, and spreads `HelpSearch::model()` in both models. A guide written before is found once it is written, or
  published, again. A search follows a write after about a second.
- **The images of the help guides** (2026-12-30) — a guide could only be text. It can now show images of the media library, and its
  readers see them without any right on the catalogue that holds them.
  - `HelpInput` takes `![description](/medias/100042)` with `medias: true`, and nothing else : no address elsewhere, no image without a
    description. `MarkdownRule` and `getMarkdownThreats()` have the same option. Without it an image is refused, as in the texts of
    `/legal`. `getMarkdownMedias()` gives the media a text names.
  - `HelpMedias` checks them before anything is written, among the catalogues the writer reads. A refusal is a `422`, with the
    `reason` (`unknownMedia`, `notAdmitted`, `propertyFull`…), `property: medias` and the key under `media`. An image the guide
    already names is not checked again : one that was thrown away does not keep people from correcting the text around it.
  - The guide is linked to the images of what is online and of its draft, by its property `medias` : the media library tells that they
    are used. A former content holds none.
  - `HelpReader` adds `medias` to a guide, a draft and a former content : the key, the type and the addresses of each image. One that
    is gone is missing there.
  - `HelpMediasController` sends the file, `GET /help/{id}/medias/{media}`, with `?size=` as the media library. A reader is given the
    images of what is online ; those of a draft or of a former content need the permission to read the drafts. Anything else is
    `404`, without telling why.
  - `HelpRegister` and `HelpReader` receive the same `HelpMedias`. Without it, nothing changes.
- **The media library no longer names a guide that is not online** (2026-12-30) — the icon of a guide may be in a catalogue everybody
  reads, and its uses gave the name of a guide nobody had published. `HelpGuideGuard`, that the type of the guides names under
  `MediaResource::GUARD`, keeps it from who may not read the drafts. It needs `oihana/php-medias` with `MediaResourceGuard`.
- **Help guides** (2026-12-30) — an application can hold the guides that show how to use it : who writes them corrects one without
  anybody reading it half done.
  - `HelpRegister` keeps what is online and, beside it, one draft. Publishing replaces the first by the second in one write. A
    draft somebody changed since it was read is neither overwritten nor published : `409`, `help_draft_changed`.
  - A language is published whole : its title, its sentence and its content. The first one of the application is needed.
  - The last ten contents published are kept, the one online among them, to go back to one of them.
  - A guide belongs to a subject, and has a place in it : `order()` sorts all the guides of a subject at once, or none of them.
  - `HelpReader` gives the guides that are online to their readers, and everything to those who write, with `?manage=true`.
  - `HelpGuidesController` and `HelpRevisionsController` are the routes, `HelpInput` checks what they receive. A guide has an icon
    once the application gives its options, as the texts of `/legal` do.
  - The reasons are `help_draft_changed`, `help_draft_missing`, `help_guide_exists`, `help_guide_not_online` and
    `help_order_mismatch`.
- **A place may be dated by a year** (2026-12-30) — `PrivacyReader` tells from when to when the rows of a place go, but only when
  their date is text. Rows that hold a year as a number, such as yearly figures, had none : the year is now told, as text.
- **The address of somebody chosen is compared whatever its case** (2026-12-29) — `PrivacyReader` ignored the case of the address
  that was typed, not of the one read on an account. An invitation sent to `Nadia@Example.com` was missed, in silence, when the
  account says `nadia@example.com`.
  - An attribute a `PrivacyKind` declares among its `emails` is an address wherever a place names it : `users.email`.
    `PrivacyRegistry::isEmail()` tells it. Every other attribute is compared as it is written.
- **The routes that answer a person who asks for their data** (2026-12-29) — the classes of `oihana\api\privacy` could find a person
  and what is kept about them, but no route used them. `PrivacyController` gives three, that an application declares.
  - `POST /privacy/search` takes an `email` or a `name`, and proposes records. Somebody then chooses those that are really the
    person, 50 of each kind at most.
  - `POST /privacy/report` takes the keys that were chosen, by kind, with an `email` when it is known. It counts and dates what each
    place holds. `POST /privacy/export` takes the same, and gives the rows too.
  - Both tell when they read, and what is never read here (`PrivacyRegistry::$excluded`).
  - `PrivacyInput` checks what is sent. `422` tells what is wrong by field, and never repeats the address nor the name.
  - Every answer is `no-store`, a refusal too.

  ⚠️ The controller does not look at who asks. The application gives the permissions, takes `email` and `name` out of the audit logs
  (`AuditLog::PATH_SENSITIVE_FIELDS`), and names the routes in `Idempotency::EXCLUDED_PATHS`.
- **Some answers are never kept for a replay** (2026-12-29) — a write sent with an `Idempotency-Key` has its answer kept for seven
  days, whatever it holds. `Idempotency::EXCLUDED_PATHS` names the paths of which nothing is kept, neither the answer nor a
  fingerprint of the request : the header is ignored there. Without it, nothing changes.
- **A text to read in full before answering** (2026-12-29) — somebody could answer to a long text as soon as it opened.
  - `PATCH /legal/{id}/draft` takes `fullReadRequired`, `true`, `false` or `null`, which is `false`. Anything else is refused with
    `422`. It never keeps a draft from being published.
  - It is kept with the version once published, and the next draft starts with it, as with the strategy.
  - Every answer that shows a version tells it, `true` or `false`. A version published before is `false` : nothing is to be migrated.
  - The application reads it, and chooses how to check that the text was gone through. The API cannot know it, and takes the answers
    as before. The fingerprint of a version does not depend on it.
- **Finding what is kept about a person** (2026-12-29) — somebody may ask for the data kept about them. The classes of
  `oihana\api\privacy` find them, count them and give them.
  - `PrivacyRegistry` tells where they are. A `PrivacyKind` is a kind of record a person is looked for in : an account, a contact. A
    `PrivacyPlace` holds something about them : the paths that lead to the person, the fields shown, how long the rows are kept.
  - `PrivacyReader` searches by email address or by name, then somebody chooses the records that are really the person. `report()`
    counts and dates, `export()` adds the rows : the last 5 000 of each place at most, with the total.
  - Only the fields a place names are shown. A free text never is, as it may speak of other people : the keys of the rows that hold
    one are given, to be read by somebody. A place that names no field is only counted.
  - Somebody chosen who is not there is refused (`PrivacyInvalidException`) : an empty answer would tell that nothing is kept.
  - `PrivacyRegistry::undeclared()` gives the collections nobody spoke of. A test that asks it fails the day one is forgotten.
- **Searching in the texts people read or accept** (2026-12-29) — `GET /legal` gave every text, and only its title could be looked
  for. `?search=retention` now finds a text by its short name, its title or its description, or by the title, the summary of the
  changes or the content of its version.
  - The versions searched are the ones the text is shown with : the one in force for a reader, and with `?manage=true` the draft and
    the one to come. A reader learns nothing of a draft, nor of a text for other roles. A version that was replaced is not searched.
  - Each model tells the fields searched and the rule of the words, with `AQL::SEARCHABLE` and the options of `Search`. A model that
    tells none finds nothing. When neither does, `search` is ignored and the list is whole, as before.
  - A search holds at most 100 characters (`LegalInput::MAX_SEARCH`), or the answer is `400` : each word is looked for in contents
    of up to 100 000 characters by language.

  `LegalReader::documents()` takes a fourth argument, `search`.
- **The color and the icon of a text** (2026-12-29) — the texts people read or accept all looked the same in a list.
  - `POST /legal` and `PATCH /legal/{id}` take a `color`, written `#RRGGBB`, and `null` takes it out. Every answer that shows a
    text gives it.
  - They take an `icon` too, the key of a media, once the application gives `LegalDocumentsController` the options of
    `MediaPropertyWriteTrait`. The media is checked before anything is written : a refused one leaves the text as it was. Without
    these options, `icon` is refused as before.
  - The icon is shown by the routes of the texts, of the caller and of a person, what they answered included, once the application
    gives the options of `MediaHeldTrait`. An icon that cannot be read hides no text.
  - They belong to the text, not to its versions : changing them publishes nothing, and nobody has to read the text again.
- **The routes that follow a text** (2026-12-29) — what lists the persons a text waits for, and what reminds them, could not be
  called by an application.
  - `LegalRecipientsController`, new, gives the persons a text is for (`GET /legal/{id}/recipients`), how many there are
    (`GET /legal/{id}/recipients/summary`), and reminds those the request names (`POST /legal/{id}/reminders`). `?pending=`,
    `?activated=` and `?search=` keep some of them ; a filter that is neither true nor false is refused with `400`, where
    everybody would have been given.
  - A reminder names one to fifty persons (`LegalInput::reminding()`). The answer tells who a mail is about to leave for, and
    who is left out, with the reason. A machine receives `403`.
  - `UsersLegalController`, new, gives the texts of one person and what they answered (`GET /users/{id}/legal`,
    `GET /users/{id}/legal/agreements`), as that person reads them. Nobody answers for somebody else.
  - `LegalAgreementsController`, new, holds what these two routes share with `MeLegalController`, whose answers do not change.
  - The application declares the routes and who may call them.
- **Reminding the persons a text waits for** (2026-12-29) — who follows a text knew who had not answered, and had to write to
  them one by one.
  - `LegalReminders::remind()`, new, sends a mail to the persons somebody chose. The mail names every text that waits for the
    person, not only the one that was asked for. Nothing is sent by itself.
  - Who is not reminded is told with the reason (`LegalSkipReason`) : nothing waits for them, they never came, or they were
    reminded a short time ago. The others receive their mail. A retired text is refused (`legal_document_retired`).
  - `LegalReminderLog`, new, keeps the last reminder of each person, whose line goes with the account, without any address. A
    person receives one mail in seven days at most, whatever the text ; the application sets the number of days. A mail that
    failed does not count, nor one that is still about to leave after an hour. Two requests at the same moment send one mail.
  - The mails leave after the response (`AfterResponse`). The texts are read at that moment : nothing leaves to who has just
    answered, nor to an account disabled meanwhile.
  - `LegalReminderMailer`, new, gives the template `legal-reminder` the title of each text, the date to answer by, and what
    changed for who answered to an earlier version. The application provides the template. `MailVariable` gains `documents`,
    `title`, `summary`, `deadline` and `openUrl`.
  - `LegalRecipients` tells the last reminder of each person, and whether another one may be sent now (`remindable`), once it
    receives the log. `among()` reads chosen persons, and `rolesOf()` the roles given to an account.
- **Who a text waits for** (2026-12-29) — each person knew which texts wait for them, and nothing told those who publish a
  text who had not read it yet : they had no one to remind.
  - `LegalRecipients`, new, lists the active accounts a text is for, by their names. Each one tells whether the text waits for
    them, whether they ever came, and their last answer that still counts. `list()` and `count()` keep those the text waits
    for or not, those who came or never did, and those a search finds.
  - `summary()` counts them in three groups that never share anybody : those who never came, those it waits for, and those who
    are up to date.
  - `LegalTimeline::sufficient()`, new, gives the versions of which one has to be answered to. `isPending()` reads it too,
    with the same answers as before. The base finds who did not answer to any of them, page by page : nothing is stored for
    it. An index on the `agent` of the answers is needed once there are many accounts.
  - `LegalReader::audience()` and `LegalAudience`, new, tell who a text is for and which versions suffice. A retired text
    waits for nobody.
  - `LegalInput` refuses the base role among the roles of a text, once the application gives its key (`baseRole`). Every role
    inherits from it, but a text looks at the roles given to the account itself : it would have reached almost nobody, where
    its author means everybody. A text without a role is for everybody.
- **What people answered to the texts they read or accept** (2026-12-29) — a text could be published and read, and nothing told who had
  read it : an application could neither show it to those who had not, nor stop showing it.
  - `LegalAgreements::agree()` keeps the answer of a person to the version in force, with its date, its language, the application and
    the fingerprint of the version. Another version is refused (`legal_version_not_current`). A request sent twice receives the first
    answer. Neither the IP address nor the browser is kept.
  - `documents()` and `pending()` tell which texts wait for a person (`pending`), and whether the application must not be used before
    they answer (`blocking`). A text waits again when a version to read again came since the last answer, even if a mistake was
    corrected after it. An answer to a version cancelled since no longer counts. `LegalTimeline` computes it at each reading.
  - `answers()` and `answer()` give them back what they read, even once it was cancelled or retired, without why nor by whom.
  - `register()` removes the answers with their account.
  - `MeLegalController` gives it four routes, for the caller alone : `GET /me/legal` (`?pending=true` for the texts that wait),
    `GET /me/legal/agreements`, `GET /me/legal/agreements/{id}` and `POST /me/legal/agreements`. A new answer is `201`, one that was
    already there `200`. A caller without an account, such as a machine, receives `403`. Nothing ever blocks a superadmin, whom the
    text waits for all the same.
  - `tokenClientId()`, new, reads the application in a token. `CheckJwtAuthentication` uses it too.
- **What becomes of a disabled account, and of the services it owns** (2026-12-29) — an application showed a disabled account
  without a word on its removal, a service whose calls are refused as an active one, and the sessions closed by a new password
  without a reason.
  - `GET /users/{id}` gives `purgeAt`, the date from which the account may be removed, once the definition of `UsersController`
    gives `PURGE_DISABLED_AFTER`, the days `auth:users:purge` counts. The command removes the account when it next runs after
    that date.
  - `DisabledAccountRetentionTrait`, new, holds the rule, and the command reads it there too : both agree on who is kept. An
    account that is active, protected, or a superadmin has no date. Neither has one disabled without a date, nor any when the
    superadmin role cannot be found.
  - `GET /services` and `GET /services/{id}` give `ownerStatus`, the state of the account that owns the service : `active`,
    `disabled` or `deleted`. The accounts of a page are read in one go, and nothing but their state is. `ServicesController`
    needs its `USERS_MODEL`.
  - `serviceOwnerStatus()`, new, holds the rule, and `CheckJwtAuthentication` refuses the calls of a service by it : a service
    shown with an active owner is not refused for its owner.
  - A session closed by a new password says `password_changed` in `revocationReason`, whether the password was changed in the
    application, after a reset, or in Zitadel. The sessions closed before keep no reason.

  A controller leaves the null fields out of its answers : without a date, or without an owner, the field is missing.
- **The routes of the texts people read or accept** (2026-12-29) — the register wrote them, and nothing let an application read or
  write them.
  - `LegalDocumentsController` and `LegalVersionsController`, new, answer the routes an application declares : the texts, their
    versions, the draft, and the gestures that publish, cancel, retire and put back. `LegalController`, abstract, holds what they
    share.
  - `LegalReader`, new, gives each person the texts for their roles, or for everybody, with the version in force and those it
    replaced. A text that is not theirs is not found. Nothing tells that a version is being written, waits for its date or was
    cancelled, nor who wrote it.
  - `?manage=true` shows everything to those who write. It needs the permission the application names, `PERMISSION`, and answers
    `403` when nothing can tell whether the caller holds it.
  - `?lang=en` gives one language, the first one of the application when a text is not translated : `inLanguage` tells which ones a
    version has.
  - `LegalInput`, new, checks what a request tells : the short name, the languages, the Markdown, the dates and the lengths. A
    title holds 200 characters, a content 100 000, a summary 2 000, unless the application says otherwise. A field it does not
    know is refused : an end date whose name is misspelt would be lost, and a version published no longer changes.
  - `legalAccountJoins()`, new, gives the joins of both models, which name the accounts by their key and their name alone.
  - `CurrentUserTrait::getCurrentUserRoleKeys()`, new, gives the keys of the roles of the caller.

  ⚠️ A date has to tell its time and its time zone, `2030-03-16T00:00:00+01:00` : else the answer is `422`.
- **The register of the texts people read or accept** (2026-12-29) — reading the versions of a text is one half ; the other is to
  write them without ever changing what somebody read.
  - `LegalRegister`, new, creates a text, writes its draft, publishes it, cancels a version, retires a text and puts it back in
    use. It works on two models of `oihana/php-arango` that the application gives, and on its languages : the first one is the
    only one a version needs, and a translation is complete or left out.
  - A version published is neither changed nor removed. What is published is what was read : the date of the draft shown is given
    back, and a draft changed since is refused. The same request sent twice publishes one version, and a number is never given
    twice.
  - The next draft starts with the version to come, or else with the one in force : what was just published is not lost.
  - `LegalRefusedException`, new, answers `409` with one of seven new reasons of `ApiReason` : `legal_document_exists`,
    `legal_document_published`, `legal_document_retired`, `legal_draft_changed`, `legal_draft_missing`,
    `legal_version_not_cancellable`, `legal_version_upcoming`. `LegalInvalidException`, new, names the fields that are missing.

  ⚠️ A date without a time zone is read in UTC. The length of a title and the Markdown of a text are not checked here : the
  routes do.
- **The versions of a text people read or accept, at any date** (2026-12-29) — an application that publishes the information on
  personal data, or its terms of use, has to tell which version was in force on a given day, and that nobody changed it since.
  - `LegalTimeline`, new, reads the versions of a text (`LegalDocumentVersion` of `oihana/php-schema`) at a date : the one in
    force, the one to come, the state and the end of each. Nothing of it is stored : no task runs at midnight, and two versions
    are never in force at once. A version cancelled brings back the one before ; one whose end has passed does not.
  - `legalFingerprint()`, new, is the SHA-256 of the short name, the number, the title and the content, in every language. The
    order of the languages does not count.
  - `getMarkdownThreats()`, new, tells what a text in Markdown must not hold : HTML, an image, a link that does not start with
    `https://`, `mailto:`, `tel:`, `/` or `#`. `MarkdownRule`, new, refuses it in a request, in each language, with a text over
    100 000 characters.

  ⚠️ `getMarkdownThreats()` prefers to refuse too much : a footnote, or a tag between backticks, is refused too. It cleans
  nothing : the page that shows the text still does.
- **A session tells whether it comes from a device its user had never used** (2026-12-29) — a list of sessions showed the browser
  of each one, and nothing told the one that person had never used.
  - `KnownDevices` keeps the devices of each user in a collection, and implements the `DeviceMemory` of `oihana/php-zitadel`. A
    device is a browser, a system and a type of device, without any version : an update of the browser does not make a new one.
  - The first device of a user is not a new one. The requests an application sends together at the sign-in all receive the same
    answer : a device stays new for one minute.
  - Neither the IP address nor the whole `User-Agent` is kept. A device is forgotten a number of days after its last use, 365 by
    default, and with its user : `register()` listens to the users removed.
  - `CallbackController` and `CheckJwtAuthentication` receive it through `DEVICE_MEMORY` (`DeviceMemoryTrait`). Without it, the
    sessions tell nothing, as before.

  ⚠️ The collection needs a TTL index on `expiresAt`, with `expireAfter` at `0` : nothing else forgets a device no longer used. It
  is a hint, not a protection : an intruder with the same browser on the same system is not noticed.
- **An email tells that someone tries passwords on an account, or that an account was locked** (2026-12-29) — nobody learnt it
  without opening the console of Zitadel. `LoginAlerter`, new, sends the email and writes a line in the audit logs :
  - from the 5th wrong password in 15 minutes on an account, then nothing for an hour on that account : one line each time
    would let a stranger fill the audit logs. The three numbers are settings ;
  - each time an account is locked.
  - `ZitadelLoginAlertWebhookController`, new, receives both events of Zitadel, `user.human.password.check.failed` and
    `user.locked`. Zitadel signs each Target with its own secret : an application declares one route and one instance for each.
  - Zitadel gives neither the address nor the browser of who tries, and tells nothing about a name that does not exist. The
    audit line names the account, and nobody as the author.
  - An account the API does not know is told too, by its identifier : it may administrate Zitadel.
  - `ExpectedAccountLocks`, new : to close every session of an account, the API locks it in Zitadel then unlocks it, and that
    lock would alert. `MeSessionsController`, `UsersSessionsController` and `UserStatusController` announce it first, given
    `UserTokensRevokerTrait::EXPECTED_LOCKS`.
  - No account is locked by the API : it tells, a person decides. Nothing changes until an application declares the routes.
- **`AuthUsersPurgeCommand` removes what the accounts no longer need** (2026-12-29) — a disabled account was kept for ever, like a
  new email address nobody confirmed. Meant to run every day ; `--dry-run` tells what would be done. The report names the accounts
  by their key alone.
  - The accounts disabled for `PURGE_DISABLED_AFTER` days are removed as `DELETE /users/{id}` removes them. `0`, the default, keeps
    them. A superadmin and a protected account are never removed, and nobody is when the superadmin role cannot be found.
  - Each removal is traced in the audit before anything else, `user.purged`, without a name nor an email. No trace, no removal.
  - An account disabled before `disabledAt` was written receives the date of the day : the time it is kept starts then.
  - A new address whose code has expired is given up, in Zitadel too, as when the person cancels it.
  - An account that waits for an invitation the base has removed becomes `expired`.
  - A step that fails does not stop the others, and the command ends on a failure.
- **`PATCH /users/{id}/status` keeps the date an account was disabled** (2026-12-29) — `disabledAt`, emptied when the account is
  enabled. Disabling again an account already disabled does not move it.
- **An email tells the team that the services of an account stopped with it** (2026-12-29) — a service is refused as soon as its
  owner is disabled or removed : the program of a partner stopped at once, and nobody learnt it. `OwnedServicesAlerter`, new,
  names the services that were working, says who stopped the account and when, and what can still be done.
  - The account is disabled : its services are left as they are, and work again once it is enabled.
    `UserStatusController::SERVICES_ALERTER` names the alerter.
  - The account is removed, on its page or by a command of the server : its services are written inactive at once, the protected
    ones too, with the reason `owner_deleted`. A list went on showing them as active. `register()` listens to the accounts removed.
  - No email leaves when no service was working. The email leaves after the response, by `SecurityAlertMailer`, and a failure is
    logged : the account is disabled or removed in any case.
  - `CallerNameTrait`, new, says who did it. It comes from `RoleGrantAlerter`, which uses it.
  - Nothing changes until an application defines the alerter.
- **An email tells the team that an account received the role `superadmin`** (2026-12-29) — a stolen or a careless account
  could make another superadmin, and nobody learnt it without reading the audit logs. `RoleGrantAlerter`, new, listens to the
  edges user → role, which every way of giving a role goes through : the page of an account, its creation, a command of the
  server. The email says to whom, by whom, when, and what to do if it was not expected. The roles to watch are a setting.
  - The role is given in any case : the email leaves after the response, and a failure is logged. Each watched role given is
    logged too, even with the alerts turned off.
  - `SecurityAlertMailer`, new, sends it, and any security alert to come : the recipients of the security, else those of the
    alerts of the scheduled jobs.
  - `CurrentCaller`, new, tells who is connected to a code that does not receive the request.
    `CheckJwtAuthentication::CURRENT_CALLER` names it ; without it, the email cannot say who gave the role.
  - Nothing changes until an application defines the alerter and calls its `register()`.
- **`SessionsController` lists the sessions of every account** (2026-12-29) — `GET /users/{id}/sessions` shows those of one
  account : to see who is connected, every account had to be opened. The list tells the session of the caller (`current`), and
  gives the photo of the person each session belongs to when its model joins them (`user`) and `MediaRelation::PORTRAITS` is
  set. It only reads : a session is closed by the route of its account.
- **An account has one business identity of each type, and a person one account** (2026-12-27) — an account could be linked to
  two salespersons, and one salesperson to two accounts : what reads « the » salesperson of an account then took the first
  one the base gave. `UserIdentitiesController`, new, serves `POST` and `DELETE /users/{id}/identities/{person}` in place of
  `EdgesController`, and refuses with a `409` that tells its reason :
  - `identity_type_already_held`, a second person of a type the account has, told in `identity_type` : the identity it has is
    removed first ;
  - `identity_already_taken`, a person who is the identity of another account ;
  - `identity_already_attached`, the same person twice on the account, a `409` that had no reason.
  - `POST /users` with a profile refuses an `owner` who already has an account, `identity_already_taken`, before anything is
    created. When they are taken while the account is being made, the account stays, without identity, and the log tells it.
  - The link stays bare : the type is read from the person. Two requests at the same moment never leave two identities of a
    type : the check is made again once the link is written, and the link is taken back.
  - An account that already has two identities of a type keeps them, and any of them can be removed.
  - `command:auth:test:identities` and `command:auth:test:profiles` check the new refusals.

  ⚠️ An application declares `UserIdentitiesController` in place of `EdgesController`, and a unique index on the `_to` of its
  edges : the index is what holds « one account for each person » when two requests come together.
- **`command:auth:zitadel:photos`** (2026-12-27) — the address of the photo a user has in Zitadel was read only when they
  signed in : one who did not come back was shown without it. `AuthZitadelPhotosCommand` reads those of every user of the API,
  and writes only what changed. `--dry-run` writes nothing.
  - `AccountPhotos::refreshAll()` does the work, and gives an `AccountPhotoOutcome` for each user.
  - Only the users of the API are asked for : an account Zitadel holds and the API does not know is never read. Nothing is
    written in Zitadel, and a photo left aside stays so.
  - Without an answer of Zitadel for a user, the address stays as it is. The command fails when it answered for nobody.
- **The refusals a person meets in the media library tell their reason** (2026-12-27) — a folder that is not empty, a name
  already taken or a right that is missing answered a sentence alone. The status and the sentence do not change : `reason`
  comes beside them.
  - `MediaRefusal`, new, for the folders and the media : `nameTaken`, `notEmpty`, `foreignFolder`, `closing`, `place`,
    `upload`, `publish`, `rightsOfUse`, `accounts`, `original`, `expires`, `partial`.
  - `MediaCatalogueRefusal` : `exists` and `manage`. A change refused by the rules, the storage or the protection of a
    catalogue answers `rules`, `storage` or `protected`, and that of a storage `rules` or `protected` : these reasons were
    thrown, and never answered.
  - `MediaPropertyRefusal` : `exists` and `holdsMedia`.
  - `MediaShareRefusal` : `mail`, when a mail does not leave, and `manage`, for a link opened again by who does not manage its
    folder ; a link that would take files, asked by who sends none there, answers `tooMuch`.
  - A file larger than what the server takes answers `tooLarge`, as one larger than what its catalogue takes.
  - A closed folder the caller does not enter still answers as one that is not there, reason included.
- **The refusals a person meets on the rights, the accounts and the services tell their reason** (2026-12-27) — most of them
  answered a sentence alone, in English, that an interface can neither translate nor recognise. The status and the sentence do
  not change : `reason` comes beside them. 28 codes join `ApiReason` :
  - everywhere : `permission_denied`, `maintenance`, and `route_not_found`, which tells an address that does not exist from a
    resource that does not ;
  - the roles and the policies : `role_system`, `role_protected`, `role_level_too_high`, `role_name_already_used`,
    `role_unknown`, `policy_system`, `policy_protected`, `policy_unknown`, `permission_not_held` ;
  - a new account : `profile_unknown`, `profile_without_role`, `profile_sets_the_role`, `profile_owner_required`,
    `profile_owner_unknown`, `profile_owner_mismatch`, and `email_already_used`, which already existed ;
  - the invitations : `user_already_activated`, `user_without_account`, `user_without_email`, `invitation_limit_reached`,
    `email_not_sent`, `mailer_not_configured` ;
  - the services : `service_limit_reached`, `service_not_owned`, `service_not_linked` ;
  - the identity provider : `zitadel_refused`, and `zitadel_not_configured` where it was missing.
  - Some come with the values that explain them, named by `ApiRefusalField` : `role`, `policy`, `permission`, `actor_level`,
    `role_level`, `limit`, `expected_type`.
  - `Refusal`, a sentence with its reason and its values, is what a check answers instead of a sentence alone.

  ⚠️ `PolicyAttachmentValidationTrait::validatePolicyAttachmentPermissions()` answers a `Refusal`, no longer a string.
- **A role a folder or a media is shared with has its color and its icon** (2026-12-27) — the shares gave a role by its names
  only : an interface that draws the roles in their color drew these ones in grey.
  - `MediaShares::present()` and `MediaShareRecipientsController` add `color` to a role, `null` when it has none.
  - With `MediaRelation::HELD` and `MediaRelation::HELD_READER`, `MediaSharesController` and `MediaShareRecipientsController`
    add its `icon` too, in its short form, to whoever reads the catalogue of the icons. The model of the roles is given under
    `recipient`. Only the icons of the roles served are read, at once.

  ⚠️ `color` needs no option : a role in an answer of these controllers, and in the shares a user receives, has one more field.
- **The photo of a person is shown beside his name elsewhere** (2026-12-27) — only the answers about the persons themselves
  held their photo : a list of shares, or of who has access to something, gave a name alone. `MediaRelation::PORTRAITS` is now
  read by four more controllers, and adds `image` to the users they name, as it is in `/users`.
  - `MediaSharesController` : the user a folder or a media is shared with (`recipient`), in the list as in the answer to a share
    made, changed or whose mail is sent again.
  - `MediaShareRecipientsController` : the users found. Only the photos of the users served are read.
  - `MediaCataloguesController` and `PermissionsController` : the users of `GET /medias/catalogues/{id}/access` and of
    `GET /permissions/{id}/access`.
  - `MediaRecipientTrait` tells a user from a role by its type : a role never has the photo of the user of the same key.

  The photos of a list are read at once. A reading that fails is logged, and the list is still shown. The shares a user
  receives, the page of a share link and the mails hold no photo. Nothing changes for a project that does not give the option.
- **A person without a photo shows that of his Zitadel account** (2026-12-27) — a user who had put a photo in Zitadel was
  shown without one until he sent it again to the media library. `AccountPhotos` gives its address. The photo is not copied,
  and nothing is written in Zitadel.
  - The address is kept in the record of the user, `accountImage`. `CallbackController` and `CheckJwtAuthentication`, given
    `AccountPhotosTrait::ACCOUNT_PHOTOS`, read it again when a session is created, once the response is sent : nobody waits for
    it. When Zitadel does not answer, the address stays ; when the photo is no longer there, the address goes. An address that
    is not in `https` is never kept nor shown.
  - `MediaPortraits` takes a `MediaPortraitFallback`, which `AccountPhotos` implements : the persons without a photo in the media
    library are looked for there, all at once. Their `image` holds `contentUrl` alone, without `_key` nor copies, which tells
    where it comes from. `GET /users/{id}/image` still answers `404` : there is no file to serve.
  - `PATCH /me/image` and `PATCH /users/{id}/image`, `{ "account" : false }`, leave that photo aside, and `true` takes it back
    (`accountImageHidden`). Someone else is changed under the rules of the photo itself : a strictly higher level, and never a
    superadmin. Without this choice, taking a photo out would bring back that of the account.

  Nothing changes for a project that gives neither option. A photo already in Zitadel shows from the next session of its user.
- **A person has a photo, held by the media library** (2026-12-27) — `MediaPortraits` holds one photo for each person, in a
  catalogue of its own. No right on that catalogue is asked : the route decides who may read or change a photo, so the
  catalogue, every photo at once, may stay closed to almost everyone.
  - `MeImageController` : `POST /me/image` receives the photo of the caller, a form with one file under `file`, and
    `DELETE /me/image` takes it out. Both answer the photo to show from now on, or null.
  - `UsersImageController` : `GET /users/{id}/image` serves the file, `?size=<name>` one of its copies. Without a size, it is
    the largest copy : the file sent, which may hold where the photo was taken, is not served when the catalogue makes
    copies. `POST` and `DELETE` change the photo of someone else, under the rules of `PATCH /users/{id}` : a strictly higher
    level, and never that of a superadmin, who changes it alone.
  - `MediaRelation::PORTRAITS`, given to `UsersController` and to `MeController`, adds `image` to the persons they show : its
    key, its format, its address and its copies, or null. A whole list is read at once. The model of the users holds nothing
    of the photo, so checking the rights of a caller reads no media. A reading that fails is logged, and the person is still
    shown.
  - A photo belongs to one person : the same file sent for two persons makes two media. The name of the file sent is not kept.
    A photo refused leaves nothing behind, and the one there stays.
  - `MediaAttacher::medias()` reads the media of a property of one media on several resources, in one reading.

  Nothing changes for a project that declares neither the option nor the routes. The copies of a photo erased are read no
  more, and leave the disk with `command:medias:copies --prune`, as those of any media.
- **The records another record holds receive their media once it is read** (2026-12-27) — a role has an icon, but the roles of a
  person came without theirs. Reading it in the query of the person would load it everywhere that query runs, the check of his
  rights included. `MediaHeldReader::show()` completes what is about to be shown instead : it takes a record, or a list of them,
  and the model of what is held by path (`roles`, `roles.policies`).
  - Each model is read once, whatever the number of records. Nothing is read when no record is held, or when the person reads no
    catalogue.
  - A media has its short form, as in the other records. It is `null` when there is none, or when the person may not see it : its
    catalogue, the trash, a closed folder.
  - A reading that fails is logged, and the record is shown with `null`.
  - `mediaReadableCatalogues()` returns the catalogues a person reads ; `MediaRelationTrait` uses it too, and answers as before.
- **The roles and the policies another record holds may be shown with their icon** (2026-12-27) — the icon of a role showed in its
  own record only : the record of a person told the color of his roles, not their icon. A definition now names, in
  `MediaRelation::HELD`, the model of the records held by path, and in `MediaRelation::HELD_READER` what reads their media :
  `[ 'icon' => [ 'roles' => 'model:roles' , 'roles.policies' => 'model:policies' ] ]`.
  - `UsersController`, `MeController`, `MePropertyController`, `ServicesController`, `MeServicesController`,
    `UserServicesController` and `AddressedPropertyController` take the option, and so do `MediaDocumentsController` and the
    controllers that extend it : `RolesController`, `PoliciesController`. The answer to a creation or a change has the icons too.
  - `PermissionsController` and `MediaCataloguesController` take it for the reading of who has access : the roles and the policies
    of `GET /permissions/{id}/access` and of `GET /medias/catalogues/{id}/access`, with the paths `roles` and `policies`. What a
    holder comes through — `services.policies`, `users.items.roles` — is told by its name, as before.
  - `MediaHeldTrait` gives it to a controller, `MediaHeldDocumentsTrait` to a documents controller.
  - Without the option, no answer changes and nothing more is read.
- **A role and a policy may have an icon** (2026-12-26) — they had a color, and an application drew the same icon for all of them. The
  icon is a media of the library, chosen in the request that changes the role : `PATCH /roles/{id}` with `{ "icon" : "100042" }`,
  `null` to take it out. Who may change the role or the policy may choose it, no new right is asked for.
  - `MediaDocumentsController` serves the documents of a collection with their media. Without `MediaRelation::RESOURCE` in its
    options, it is the generic `DocumentsController`.
  - `RolesController` and `PoliciesController` extend it. Nothing changes for them until their definition names a type of resource.
  - A new role gets its identifier and inherits from the base role as soon as it is written, before its icon is linked : an icon
    thrown away at that very moment no longer leaves a role that gives no right. The answer to the creation now tells the
    `identifier`.
- **A catalogue of the media library may have an icon** (2026-12-26) — it had a color. `PATCH /medias/catalogues/{id}` and the `POST`
  take `icon`, the key of a media, `null` to take it out ; the catalogue is served with it, and `writes` tells it, of the type
  `media`, with the property whose rule it must meet. Who manages the catalogue chooses it, on a protected one too : it belongs to
  its display.
  - `MediaCataloguesController` takes the options of `MediaPropertyWriteTrait`. Without `MediaRelation::RESOURCE`, nothing changes :
    no icon is read, and the field is refused as an unknown one.
  - The icon is a link, not a field of the document : the export of the catalogues does not carry it, that of the media does.
  - `MediaCatalogueDestroyer` takes `releaser` and `resource`, optional : a catalogue destroyed lets its icon go.
    `MediaReleaser::forgetKeys()` does what `forget()` does, with the keys of the resources instead of the notice of a signal.
- **A folder of the media library may have a color** (2026-12-26) — all the folders looked the same. `PATCH /medias/folders/{id}` and
  the `POST` take `color`, `#RRGGBB`, `null` to take it out ; another writing answers `422`, and nothing is written. Every folder
  is served with it. Who may rename a folder chooses its color, by a share too.
  - The archive of a catalogue carries the color of its folders. The import gives it to a folder it makes ; one that is there
    already keeps its own, as its description. An archive written before is still read : its folders have no color.
  - The folders of a path, `ancestors`, and the folder of a share, `object`, are served with their color (2026-12-27), null
    without one : who received a folder saw it in the color of its catalogue, then in its own once it was open.
- **A type of resource may be read without an account** (2026-12-26) — `GET /medias/{id}/usages` names a resource only for who may
  read it, and asked for the right to read one resource of its type. A type whose route asks for no account has no such right :
  its name was told to nobody, not even to who holds every permission.
  - `MediaResource::OPEN`, optional, false unless told : no right is asked for, and the name is told to whoever reads the media.
    The media that a property no longer takes are named the same way.
- **A catalogue may be given to roles of its own** (2026-12-26) — every new catalogue is given to the same roles. One whose media show
  in the whole application had to be taken back from a role by hand. `MediaCatalogueRights` takes `givenToByCatalogue`, the roles by
  key of catalogue : `[ 'logos' => [ 'superadmin' ] ]`. `grant()` and `publish()` follow it ; the other catalogues keep the
  roles of `givenTo`.

  ⚠️ `MediaCatalogueRights::check()` takes the key of the catalogue first, then the policies.
- **An address may be public for one method** (2026-12-26) — the list of the addresses read without a token holds paths. An address given
  to be read by everybody was then open to every method : its `PATCH` passed without a token, nor any permission. An entry may now
  name its method : `GET /settings/interface` opens the reading alone. `AuthPassthroughTrait`, the rate limiter and
  `needsWriteListeners()` read it the same way.
  - An entry without a method covers them all, as before. The method is the one named, and no other : `GET` does not open `HEAD`.
  - An entry written wrong, `GET,PATCH /settings`, opens nothing.
  - `auth:generate:permissions`, `auth:routes:dump` and the probe of the services take the same writing in their prefixes : the
    reading is left aside, the change is still listed, and gets its permission.
  - Three functions hold it : `splitMethodPattern()`, `matchRequestPattern()` and `matchRoutePrefix()`.
- **The diagnosis tells the resources without the media they need** (2026-12-26) — a property that needs its media (`required`)
  is never emptied, but nothing told that it was never filled. `MediaPropertyDoctor` now does :
  `The property of media "shops.logo" needs its media : 2 resource(s) without one, choose it.`
  - A media of the trash or of a closed folder does not count : no resource shows it. A property turned off is not asked.
  - It is an alert, so `command:medias:doctor` ends on a failure until the media is chosen. `command:medias:properties list`
    shows it too.
  - `MediaPropertyReview::holders()` returns the resources that show a media of a property.

  ⚠️ Nothing changes until the project gives the container to `MediaPropertyDoctor` (`container`).
- **A record read without an account shows its public media** (2026-12-26) — a visitor reads no catalogue, so a record given
  to everybody showed no media, even published. `MediaRelation::OPEN` names the catalogues everybody reads in the records of a controller.
  - Only their public media are shown. One that is not published, or whose rights have ended, is taken out for everybody : `null`,
    or one less in a list. Not even its name is told.
  - The option opens these records only. It gives no right on the media library, nor to choose a media the caller does not read.
- **A permission tells who holds it** (2026-12-26) — nothing answered « who can delete an account ? » : one had to open every role,
  every policy and every account. `PermissionsController::access()`, for `GET /permissions/{id}/access`, gives the roles, the
  policies, the services and the users that hold a permission. `PermissionHolders` reads them.
  - Each one tells whether it is given the permission itself (`direct`), and through which role or policy it comes. Both may be
    true. A blocked account stays in the list, its `status` — `active` for a service — telling it.
  - `everyone` is true when the base role holds the permission : every role inherits it. The users are then only those who hold it
    by another way.
  - The users come by page, 50 by default, `?limit=` and `?offset=` ; `users.total` counts them all.
  - A list the caller cannot read is **absent**, never empty, and is not named anywhere else : it asks for `roles:list`,
    `policies:list`, `services:list` or `users:list`. The option `REQUIRES` names other permissions.

  ⚠️ Nothing changes until the project declares it : a `PermissionHolders` under `PermissionsController::HOLDERS`, and the route.
- **A file is checked without entering the media library** (2026-12-26) — the way in checked a file and stored it in one go, so
  a run could not tell what would be refused before it is confirmed. `MediaRecorder::check()` runs the checks of `record()`, in
  the same order, and returns what is read of the file, a `MediaEntry` : its type, its size, its hash, its dimensions. Nothing is
  stored, and the team gets no email for a want of room.
  - Several files are checked one after the other : `entering` and `stored` hold the bytes of those already let in, so that the
    last is refused when there is no room for all. `mediaAssertStorageRoom()` takes these bytes too, `pending`.
  - `MediaEmbedRecorder::check()` does the same for a media of another site. It asks the site, as the way in does.
  - `MediaThumbnailer::check()` is public : it tells whether a picture can be used, before it is written again.
- **A folder is found by the names that lead to it, and made outside a request** (2026-12-26) — `MediaFolders::childOf()` returns
  the folder of a parent that has a name, case and edge spaces ignored. `MediaFolders::make()` writes a new folder with its path,
  its closed folder and who makes it : the controller of the folders now uses it, and a command may.

  ⚠️ The model given to `MediaFolders` must implement `InsertModel` too. `Documents` does.
- **A type of resource tells the field that names the same resource in every instance** (2026-12-26) — the key of a resource changes
  from one database to another. `MediaResource::IDENTIFIER`, optional, names a field that does not : a code given by another
  software, or a name taken once.
- **The media of a catalogue are written in one archive** (2026-12-26) — the export of the catalogues carries their settings, not
  their media : a catalogue prepared on an instance had to be sent again, file by file, to another. `MediaExporter::export()`
  writes a ZIP another instance can read : a description, `manifest.json`, and each file once, named by its hash, in `files`.
  - Carried : the file, its picture, its subtitles, what the record tells of it, its folder, whether it is published, and the
    resources that use it when their type tells its `IDENTIFIER`. Not carried : the keys, the people, the shares, the journal,
    the trash, the closed folders. The `MediaExport` returned counts what stayed out.
  - One folder may be written alone, with all it holds ; it keeps its path. An archive holds 4 GiB at most.
  - Nothing is written while a file is missing, nor over a file already there. Only the account that writes the archive reads it.
  - `MediaResourceIdentifiers::of()` reads the identifiers of several resources of a type at once, and
    `MediaAttacher::uses()` gives the place of each link too, `position`.
- **An archive of media enters the catalogue of another instance** (2026-12-26) — an export was written, and nothing read it.
  `MediaImporter::import()` brings its media in a catalogue that is already there, by the way every file enters : one its rules
  refuse stays out, named with its reason, and the others enter.
  - `command:medias:export <catalogue> <file> [--folder <key>]` writes an archive. `command:medias:import <file> [--to
    <catalogue>] [--yes]` reads one ; without `--yes` nothing is written, and it tells what would enter, be published or be
    refused. An import that wrote something leaves one trace in the audit, `medias.import`.
  - An import may be run again : a media already there is neither made twice nor changed, a folder of the same name at the same
    place is used. Nothing enters a closed folder.
  - A media takes its place back in the resources of the same identifier. A property that holds another media keeps it ; a
    resource that is not there, or that several share the identifier of, is told, and the media enters all the same.
  - A media published is published again only in a public catalogue, while its rights last. It has no owner. A photo shows no
    more than its record did.
  - Every file is checked against its hash, and an archive that names a file it does not hold is refused as a whole.
  - `MediaResourceIdentifiers::keyOf()` finds a resource by its identifier, `MediaAttacher::propertyFor()` asks a property about
    a media that is not there yet, `MediaSubtitler::check()` checks subtitles without storing them.
- **A property refused tells why, with the values at fault** (2026-12-26) — making, changing or trying a property that asks more
  than its catalogues allow answered `422` with a sentence, in English, that a client could only show as it is. The answer now
  carries a `reason`, a value of `MediaPropertyRefusal`, and the values : `"reason" : "maxBytes" , "maxBytes" : 5242880 , "limit" : 1048576`.
  - Six reasons : `unknownResource`, `unknownCatalogue`, `mimeTypes`, `maxBytes`, `images`, `shape`. The first rule broken is told.
  - `catalogues` and `mimeTypes` list every value at fault : the message named the first alone.
  - `MediaPropertyRefusedException` carries them. It is an `InvalidArgumentException`, as before : who catches one has nothing to change.
  - A body that cannot be read still answers `422` without a reason.
- **The rule of a property tells its label, and what becomes of a media it lets go** (2026-12-26) — `rule()` of
  `MediaPropertiesController` gives two more fields : `alternateName`, null for a property without a label, and `onRemove`, so
  that who removes a media is warned before its file is erased.
  - A property that asks for a smallest image no longer offers the other files. A PDF has no size : it was offered by the rule,
    then refused. `MediaProperty::accepts()` now leaves such types out, and a catalogue that has no other is left out of the rule.
    A SVG passes, whatever its size.
  - `MediaProperty::asksImages()` tells whether a property asks for a smallest image.
- **A record shows the media of the records it holds** (2026-12-26) — a resource gave their copies to its own media only. The icon
  of a category, read in a product, had neither copies nor public address, and showed the fields that decide of them.
  - `MediaRelation::FIELDS` takes a path too, `category.icon` : through an object, an array, or a list of them. A path that leads
    nowhere is left as it is ; one with a missing name, `category.`, is refused when the controller is made.
  - `MediaRelation::SHORT`, a new option, names the fields whose media are shown in their short form : `_key`, `encodingFormat`,
    `contentUrl` and `thumbnail`. A field named in both options is short. `mediaShortForm()` does it.

  A controller that gives names alone shows its media as before.
- **The command of the properties installs, shows and removes them** (2026-12-26) — `command:medias:properties` only carried the
  properties from an instance to another : a new server had them made by hand, and a property used by many resources was emptied
  one resource at a time. It has four new actions.
  - `list` shows each property : its media, those in the trash, those it no longer takes, its state, what goes wrong.
  - `init` makes the properties of the instance that are not there, and never touches the others. Give them in the option
    `DEFAULT_PROPERTIES`. A catalogue that is missing stops it before anything is made.
  - `system <key> <true|false>` sets the flag of a property the application needs.
  - `destroy <key>` tells how many links would go ; `--yes` asks for the key again, writes the property and its links in a JSON
    file, then removes them. The media sent for these resources alone go to the trash, and are never erased, whatever the rule of
    the property says. It also cleans the links of a property that is gone, and refuses one the application needs.
  - `MediaPropertyDestroyer` does it ; `MediaAttacher` gives `held()`, `discard()` and `counts()`, `MediaProperties` gives
    `system()`. `MediaReleaser` takes `erase : false` to send to the trash at most.
  - `init`, `system` and `destroy` leave their trace in the audit.
- **The diagnosis of the media library looks at the properties** (2026-12-26) — it only told a property whose catalogues took no
  file any longer. With `MediaPropertyDoctor`, its new argument `propertyDoctor`, it alerts on a property that is missing, whether
  the instance declares it or a type of resource shows it ; on one whose type is gone, or shows it with another shape ; and on
  links to a property that is no longer there.
  - `command:medias:doctor` also counts the media their property no longer takes. This is no alert : a rule made stricter refuses
    them on purpose, and they stay.
- **The rule of a property is asked before it is written, and read by who chooses a media** (2026-12-26) — a rule was known only to
  who may change it : an application offered any file, then showed a refusal. And nothing told, before a rule was made stricter, how
  many media it would refuse. `MediaPropertiesController` has three new methods, each for a route of its own :
  - `rule()`, `GET /medias/properties/{id}/rule` : whether the property takes media and needs one, how many, the smallest image, and
    its catalogues, each with the types of file and the weight really taken — those of the property and of the catalogue together. A
    catalogue the caller does not read is left out, so that the route may be open to every account.
  - `check()`, `POST /medias/properties/{id}/check` : the body of a change, refused as the change would be, and nothing written. It
    answers how many media the new rule would refuse, by reason.
  - `unadmitted()`, `GET /medias/properties/{id}/unadmitted` : the media refused today, page by page, each with its reasons, its
    resource and the type of this one. A media the caller cannot read gives its key alone.

  They take new options, `CATALOGUES`, `MEDIAS` (the object of the media controller) and `RESOURCES`, and `REVIEW`.
  `MediaProperty::accepts()` gives the types of file a property and a catalogue both take, `MediaProperties::preview()` a property
  as a change would make it.
- **The types of resource that hold media are listed** (2026-12-26) — `MediaResourcesController`, for `GET /medias/resources` : the key,
  the label, the path and the properties of each type declared, so that a form offers them to who makes a property.
- **A property tells what it holds, and which of its media it no longer takes** (2026-12-26) — the rules of a property may
  become stricter while resources use it, and the media already linked stay. Nothing told how many there are, nor which ones the
  new rules refuse. A property read now carries `mediaCount`, `trashCount`, `unadmittedCount`, and `unadmittedReasons`, how many
  by reason : `{ "maxBytes" : 2 }`.
  - `MediaPropertyReview` counts them for several properties in one reading, and `unadmitted()` returns the links to the media
    refused, each with its `reasons`. It takes a property with other rules than those stored, to try them.
  - The reasons are those of `MediaUnadmittedReason` : `catalogue`, `max`, `maxBytes`, `mimeType`, `minHeight`, `minWidth`.
    `mediaUnadmittedReasons()` gives those of a media, `MediaProperty::reasons()` those of the property alone ;
    `MediaProperty::refusal()` puts the first one in a sentence.
  - A media of the trash is counted apart, and never refused : no resource shows it.

  The counts are given by `MediaPropertiesController` when it receives its new option, `REVIEW`.
- **A type of resource tells its label, and the properties it shows** (2026-12-26) — a property is made in the data, but only
  the code shows it on a resource : one could make a property nobody would ever see. The declaration of a type now takes, both
  optional, `MediaResource::ALTERNATE_NAME` and `MediaResource::FIELDS`, `[ 'logo' => false , 'photos' => true ]` : true for a
  list, false for one media.
  - A property read carries `declared` : false when its type does not show it, null when its type does not tell.
  - `issues` has two new values : `unknownResource`, the type is no longer declared ; `shape`, the type shows one media and the
    property is a list, or the other way round.
  - `GET /medias/{id}/usages` adds to each link `resourceType`, the label, the path and the properties of its type, so that an
    application names the resource and opens it.
- **A media is chosen in the request that changes its resource** (2026-12-26) — to change the colour of a shop and its logo, an
  application had to send two requests, to two routes. A field of a payload now takes a media by its key, or `null` to take it
  out : `PATCH /shops/12 { "color" : "#22C55E" , "logo" : "1048576" }`.
  - The type of the field is `MediaFieldType::MEDIA`, its name the one of the property, of one media. The controller uses
    `MediaPropertyWriteTrait`, with the options `ATTACHER`, `RESOURCE`, `RESOURCES` and `RELEASER` of `MediaRelation`.
  - A media that is refused leaves the whole resource as it was. The answer gives `reason` and `property` ; a media or a property
    that is not there answers `422`, for a `404` says that the resource does not exist.
  - A media the caller does not read is answered as one that does not exist : `MediaAttacher::assertReplaceable()` takes the
    catalogues the caller reads.
  - `PATCH` leaves a media it does not name ; `PUT`, which writes the whole resource, takes it out ; `POST` gives one to a new
    resource. The media that left follows the rule of its property, `onRemove`.
- **A media can be checked before its resource is written, and taken out without its link** (2026-12-26) — to write a shop and its
  logo in one go, one had to write the shop first, then learn that the logo was refused : half of the request was done. And to
  take the logo out, one had to know the key of its link.
  - `MediaAttacher::assertReplaceable()` refuses what `replace()`, or `clear()`, would refuse, and writes nothing. It takes no key
    for a resource about to be created.
  - `MediaAttacher::clear()` empties a property and gives back the links removed, for `MediaReleaser::release()`. A property that
    needs its media, or whose media a source set, is not emptied ; one that is empty already is left as it is.
  - `mediaRelationBinds()` gives the default binds of a model whose records show media : `AQL::BINDS => mediaRelationBinds()`.
    Without it, what reads the model on its own, as a command, is refused by the base ; with it, the record is read and its media
    are `null`.
- **A share says whether its catalogue publishes a file as soon as it enters** (2026-12-26) — whoever sends a file into a folder
  shared with him may not read its catalogue : he only has what the share says of it. Nothing there told that his file would be
  public at once, so an application could not warn him. The `catalogue` of a share now carries `autoPublish`, next to
  `captures` and `embeds` : always `true` or `false`.
  - The rights do not change : a catalogue that publishes at once still asks for the capability that publishes its media, but
    in a closed folder.
- **A SVG gives its width and its height** (2026-12-25) — only an image made of pixels was measured, so a page did not know how
  much wider than high a SVG is, and kept it a square. `MediaRecorder` now writes the `width` and the `height` its file tells,
  read by `getSvgDimensions()` of `oihana/php-files` : `<svg viewBox="0 0 246 80">` gives `246` and `80`. They give its shape,
  not a number of pixels : it is drawn at any size without loss.
  - A SVG that tells none enters as before, with neither. It is never a refusal.
  - Nothing else changes for a SVG : no copies, no `maxPixels`, no data of a photo, and its file is never changed.
  - A SVG takes part in what reads these two fields, as a filter, a sort, or the page of a share link.

  ⚠️ The SVGs already in the media library stay without dimensions : an application that wants them writes them once.
- **A property says what becomes of its media when its resource goes** (2026-12-25) — a photo taken for one visit stayed in the
  media library for ever once the visit was removed : nobody could tell it from the others, and nothing threw it away. A
  property now has `onRemove` : `keep` (the default), `trash`, or `purge` for a personal data, erased at once. It applies when
  the resource is removed, when the media is taken out or replaced, and when `command:medias:doctor --prune` removes the links
  of a resource that is gone.
  - A media leaves only when its file was sent for this resource, **and** nothing else uses it. A media chosen in the media
    library always stays, and so does a file the media library already held.
  - A link tells it with `own` : `true` for a file sent through the property. A link already written has none, which is `false`.
    The body of `POST` and `PUT /{type}/{id}/medias/{property}` may say `"own" : true` of a media sent just before ; it is
    refused, `409`, reason `notOwn`, unless the caller sent it, still owns it, and nothing else uses it.
  - The media library acts by itself : who removes the resource needs no right on the catalogue. `trashedBy` names who took the
    media out, when known.
  - A media that cannot leave is told to the log : the resource is removed all the same.
  - Changed later, `onRemove` holds for what is removed from then on.
  - `MediaReleaser` holds the rule, `MediaOnRemove` its values, `mediaTrashFields()` what is written on a media thrown away.

  ⚠️ Nothing leaves until `MediaReleaser` is declared. Connect its `forget()` to the `afterDelete` signal of the model of each
  type, in place of what removed the links ; give it to `MediaAttachmentsController` with its new option, `releaser`, and to
  `MediaDoctor` with its new argument of the same name.
- **A property the application needs is neither removed nor stopped** (2026-12-25) — an administrator could remove by a route
  the property a screen reads. A property may now be `system` : `DELETE`, and `PATCH` with `active` on `false`, answer `403`,
  reason `system`. Its limits still change. Only `command:medias:properties import` sets it : a route that names it answers
  `422`.
- **The last media of a `required` property is replaced, never taken out** (2026-12-25) — `DELETE` of its link answers `409`,
  reason `requiredProperty` ; `PUT` replaces it. A source that would empty such a property leaves it as it is, and
  `MediaAttacher::sync()` reports it. The resource itself is still removed, with its links.
- **A media in use is no longer taken away without a word** (2026-12-25) — whoever threw away a picture was not told that
  three shops show it : their pages were left with a hole. What takes a media away from the resources that use it now answers
  `409`, reason `used`, with `count`, how many times it is used. The same request with `?force=true` does it.
  - It holds for a media thrown away, unpublished, filed in a closed folder, and moved to a catalogue that ends its
    publication or to a closed folder. Where it is used is read on `GET /medias/{id}/usages`.
  - A property may be `required` (`false` by default) : a media it holds is never taken away, confirmed or not. The answer is
    `409`, reason `requiredProperty` ; the media is replaced there first.
  - The caller is checked first : who may not do it is not told that the media is used.
  - The end of the rights of use takes a media away without asking : it is owed.
  - A link whose resource is gone is no use. The links stay : a media restored is shown again.
  - Closing a folder is not refused : `closing`, what it would do, tells how many of its media are `used`.
  - `command:medias:catalogues` : `trash` and `move` tell how many media are used, and `--yes` confirms them. A catalogue that
    holds a media a property needs is neither emptied nor destroyed with `--now`, and a closed folder is not emptied.
  - `MediaAttacher` holds the rule : `uses()`, `used()`, `assertReleasable()`.

  ⚠️ `MediaClosedFolders` and `MediaCatalogueDestroyer` check it only when they are given their new argument, `attacher`, and
  `MediaFoldersController` counts the media used only with its new option of the same name : add them to their definitions.
  Without them, nothing changes there.
- **A catalogue publishes its files as soon as they enter** (2026-12-25) — in a library of icons, each file had to be sent, then
  published by a second request ; forget it, and the icon was shown to nobody without an account. The new rule `autoPublish`
  of a catalogue does both at once : the record is written with `datePublished` and `publishedBy`, who sent it.
  - It is `false` by default, and asks for a `public` catalogue : `422` without it. It is changed as the other rules, by
    `PATCH /medias/catalogues/{id}` or by `command:medias:catalogues change icons --auto-publish true`. Turned on, it
    publishes none of the media already there ; turned off, it takes none back.
  - It holds for a file sent to `/medias` or through a property, and for a media moved from another catalogue.
  - Whoever sends or moves must then hold `publish.<key>` beside `upload.<key>`, also in a folder shared with him : `403`
    otherwise, and nothing is written. `can.upload` of the catalogue and of its folders says so beforehand.
  - A file received by a share link is **never** published this way : it comes from someone without an account. A person
    publishes it after having seen it.
  - Nor is a media of a closed folder, a media of another site, or one whose rights of use have ended : they enter,
    unpublished. In a closed folder, a share that lets send there is enough.
  - From the console no right is checked : `move` warns, before it writes, that the target publishes at once.
  - `mediaAutoPublication()` holds the rule. `MediaMover::move()` takes who moves the media, `$account`, optional.
  - `MediaRecorder` refuses `datePublished` and `publishedBy` from its caller : it writes them itself.

  ⚠️ It needs `oihana/php-schema` at `b6b8a808`.
- **Any site may read the paths that are public** (2026-12-25) — a browser shows the subtitles of a video from another site,
  or gives a file to a script, only when the API allows that site. `Cors` had one list of origins for every path : each site
  that shows a published file had to be added to it.
  - `Cors::PUBLIC_PATHS` lists the beginnings of the paths any site may read, as `/files/` : the response always carries
    `Access-Control-Allow-Origin: *`, without credentials, and is the same with or without an `Origin`. Every other path keeps
    `Cors::ALLOWED_ORIGINS`. An entry that does not start with `/` is left out, and so is `/` alone.
  - `SecurityConfigTrait::PUBLIC_PATHS` names the key, `[security.cors] publicPaths`.
  - A response made for a list of origins now always carries `Vary: Origin`, also for an origin that is refused and for a
    request without one : a browser no longer gives a page the response it kept for another.

  ⚠️ It needs `oihana/php-middleware` at `7356645`. Without `publicPaths`, no path is opened.
- **A video takes subtitles, one file for each language** (2026-12-25) — a player shows subtitles only when it is given them
  apart from the video. They are now kept with it, as the picture of a PDF is : no media of their own, they follow the video
  in the trash, the purge, the diagnosis and a change of storage.
  - `MediasController::postSubtitle()`, for `POST /medias/{id}/subtitles` : a form with `file`, `inLanguage` and `name`,
    optional. A language sent again replaces the former file, and leaves the others.
  - `MediasController::deleteSubtitle()`, for `DELETE /medias/{id}/subtitles/{inLanguage}`.
  - `MediaSubtitler` checks the file : a WebVTT in UTF-8 with one text at least, 1 MiB at most, 20 languages for a video. What
    cannot be used answers `422`, reason `subtitle` ; so does a media that is not a video kept here. A SubRip (`.srt`) is
    converted by the sender.
  - A language has one spelling, `pt-br` is kept as `pt-BR`, and gives the subtitles their name when the form has none :
    `Français`, `Português (Brasil)`.
  - The right to change the video is the one asked, as for its picture.
  - The record gives them under `subtitles`, one `MediaObject` of schema.org for each language, in the order of their codes :
    `name`, `inLanguage`, `encodingFormat` and `contentUrl`. A video without subtitles has no such field.
  - `GET /medias/{id}/content?subtitle=fr` reads them, for whoever reads the video ; a language it does not have answers `404`.
    The address of the record carries the version of the file, `&v=…`, and is kept for good by the reader. The journal of the
    shares writes nothing of it : the video was not opened.
  - `mediaSubtitlesCondition()` is the filter `subtitles` of a list, for the `AQL::FILTERS` of the model : the media with
    subtitles in a language (`"val":"fr"`), in one of several (`"op":"in"`), or without any (`"val":null`), and their
    opposites, `ne` and `nin`.
  - The subtitles of a published video are read without a token, `GET /files/{id}?subtitle=fr`, and its record gives this
    address. They are kept as long as the video, never for good. A signed link opens the video only.
  - A share link gives them with the video its page plays : `subtitles`, an empty list without any, and
    `GET /links/{token}/medias/{id}/content?subtitle=fr`. A link that does not let see the video, as one that caps its
    downloads, answers `403`. Nothing is counted nor written in the journal, and an archive holds the video only.

  ⚠️ The controller needs its new option `MediasController::SUBTITLER`, and the two routes and the filter are declared by the
  application.
- **A video or a sound of another site takes a picture** (2026-12-25) — the last step for the videos and the sounds of YouTube,
  Vimeo and SoundCloud : a list showed the same icon for all of them. The picture is sent by the person or the application ;
  no site is asked for one.
  - `POST /medias`, and the sending through a property, take `thumbnail` beside `embedUrl` ; `POST /medias/{id}/thumbnail`
    gives one later, or another one, and `DELETE` takes it away. A picture that cannot be used refuses the whole sending,
    `422`, reason `thumbnail`. The rules on its weight and its size are those of the picture of a PDF.
  - The record gives its copies under `thumbnail`, at the sizes of its catalogue. `GET /medias/{id}/content?size=…` reads
    them ; without a size, `404` : the media has no file here, and its record gives no `contentUrl`. No public address and no
    signed link opens them.
  - The picture is kept in the storage of the catalogue, and the record names that storage as long as it has one.
  - The diagnosis checks the picture and never prunes it, the purge erases it with its media, a change of storage moves it, and
    its copies are made and kept as those of a photo : `MediaDoctor`, `MediaPurger`, `MediaStorageMover` and `MediaCopier`
    read every record that names a storage, no longer the hosted ones only. `MediaDoctor::BIND_NATURE` and
    `MediaCopier::BIND_NATURE` are gone with the condition they served.
  - `MediaThumbnailer::storageOf()` tells the storage of a media without a file.

  An application gives its `MediaThumbnailer` to `MediaEmbedRecorder` (`thumbnailer`) : without it, a picture sent beside an
  address is a failure of the server.
- **A video or a sound of another site enters the media library by its address** (2026-12-25) — the third step for the
  videos and the sounds of YouTube, Vimeo and SoundCloud. No file is kept here : the media stays on its site.
  - `MediaEmbedRecorder` is their only way in, as `MediaRecorder` is the one of the files. The checks come first, the call
    to the site last, once. The title goes in `name`, the author in `creditText`, the length in `duration` ; what the caller
    gives goes first. `embedUrl` is the address of the page, written again, and `source` the site and its identifier there.
  - `POST /medias`, and the sending through a property of a resource, take `embedUrl` in place of `file` : both, or none,
    answer `422`. The rights are those of a file. New reasons : `unreadableEmbed`,
    `embedNotAllowed` and `embedNotFound`, all `422`.
  - A site that does not answer refuses nothing : the record is named by the caller, or `YouTube jNQXAC9IVRw`.
  - The rule `duplicates` knows the same media by its `source`, whatever the address that led to it.
  - It moves to a catalogue that takes its site, whatever its `maxTotalBytes`, and is linked by a property that takes
    `video/*` or `audio/*` (`mediaFormat()`).
  - Its length may be corrected, its address never. It is not published : `409`, reason `notHosted`.
  - The media a catalogue no longer takes (`?admitted=false`, `mediaUnadmittedFormats()`) are judged by their site
    (`Catalogue::takes()`), and counted under its name.
  - The media of a resource tell `embedUrl`.
  - `MediaEmbedReader` writes a line in the log when a site refuses a media, with its status : a site that keeps the server
    away is seen.

  An application gives the way in to `MediasController` and `MediaAttachmentsController` (`EMBEDS`), and the same
  `MediaEmbeds` to `MediaMover`. Without the way in, the form takes no address, as before.
- **A catalogue names the sites whose media it takes** (2026-12-25) — the second step for the videos and the sounds of YouTube,
  Vimeo and SoundCloud. No media is made from an address yet.
  - `embeds` is a rule of a catalogue, a list of names (`[ 'youtube' , 'vimeo' ]`) : none by default, so nothing opens with the
    update. It changes with the right of the rules, by the routes or by the command (`change posters --embeds youtube,vimeo`,
    empty for none), is exported and imported, and is served as an empty list when there is none. A catalogue shared with
    someone who does not read it tells it too, with the types it takes.
  - A name the instance does not keep is refused, `422` with the reason `embeds` (`MediaCatalogueRefusal::EMBEDS`) and the
    names. Only what a change sends is checked : a site no longer kept does not block the change of another field.
  - `MediaEmbedsController` lists the sites of the instance, `GET /medias/embeds` : their `name`, their `alternateName` and
    the `additionalType` of their media.
  - `command:medias:catalogues types` shows the sites too, and `list` those of each catalogue.
  - `MediaDoctor` tells what `[medias.embeds]` could not give, and the catalogues that name a site no longer kept.

  An application gives the same `MediaEmbeds` to `MediaCatalogues`, `MediaDoctor`, the controller and the command. Without it,
  they keep the three sites. It needs the `embeds` of `MediaCatalogue` of `oihana/php-schema`.
- **The address of a video or of a sound of another site is read** (2026-12-25) — a video published on YouTube cannot enter the
  media library : it takes files only. This is the first step : no route uses it yet.
  - `oihana\api\medias\embeds\MediaEmbeds` reads an address pasted by someone and gives a `MediaEmbed` : the site, the
    identifier of the media there, the address of its page written again. Null for an address of another site, a playlist, a
    channel, a profile or an album. It reads three sites, each by its class : `YouTube`, `Vimeo`, `SoundCloud`.
  - `[medias.embeds] services` keeps some of them (`MediaConfig::EMBEDS`, `MediaConfig::SERVICES`), all when absent. A name
    that is not known is left out and said in `issues` ; a value that is not a list keeps none.
  - `MediaEmbedReader` asks the site the title, the author and the length of the media (`MediaEmbedFacts`), by oEmbed, without
    a key or an account. The texts are cleaned and cut at 200 characters ; the HTML, the description and the picture the site
    gives are not read. A media the site does not have, or does not let be played elsewhere, throws
    `MediaEmbedNotFoundException` ; a site that does not answer tells nothing, and a line is written in the log.

  The address pasted is never called : only the oEmbed address of the site is, a constant of its class. No redirection is
  followed, a call lasts 5 seconds at most, an answer is cut at 256 KiB. The page of a media that is not listed holds its key :
  it goes neither in the log nor in the message of the exception.
- **A folder tells how many files sent by share links wait for it** (2026-12-25) — to know which folders have some, an
  application had to read the deposits of each folder.
  - `MediaFoldersController` takes the option `DEPOSITS`, a `MediaDeposits`. A folder whose `can.deposits` is true then gets
    `pendingDeposits` : the files not examined yet, and those held until someone decides ; zero when there is none. One
    refused is not counted, nor one sent to a folder it holds. Nobody else gets the field. It is told by the reading of a
    folder, by the list, and by the answer of a folder made or changed.
  - `MediaDeposits::waiting()` counts them for several folders in one reading : a page costs one query more, or none when the
    caller manages none of its folders.

  It needs the `pendingDeposits` of `MediaFolder` of `oihana/php-schema`. Without the option, nothing changes.
- **An archive the antivirus may not have read is held** (2026-12-25) — ClamAV answers `OK` for a zip compressed by a method it
  does not know : a file sent by a share link would have entered its folder unread. No setting of ClamAV changes it.
  - `isOpaqueArchive()`, of `oihana/php-files`, tells such a file, and `MediaDepositExaminer` asks it once the examiner has
    called the file clean : it is `held`, `unexamined`, with the name `Archive.Unread`, and who manages the folder decides.
    True for a zip that uses another method than the two all the tools use, one that cannot be opened or contradicts itself,
    a RAR, a 7z, and a zip that holds one of them, at any depth. The Office and OpenDocument files are zips too. In doubt,
    true : past five archives in one another, 10,000 files, or 100 MiB of archives once unfolded.
  - `MediaDepositDoctor` gives the examiner a fourth file : a small zip that holds a tar of 27 MiB, whose last file is the test
    virus. The virus is a file of its own, because ClamAV knows EICAR at the very start of a file only : placed after a filling
    in the same file, it was called clean by a ClamAV well set, and the check always failed. ClamAV cuts a file
    it unfolds at `MaxFileSize`, 25 MiB as Debian installs it, and calls the rest clean, even with `AlertExceedsMax yes` :
    ⚠️ `MaxFileSize` must be above `MaxScanSize` in `clamd.conf`, `200M` and `100M`.
  - `mediaZipEntry()` takes `deflated`, to write a small archive that holds a large file, and `mediaTar()` writes a tar in memory.
  - `ext-zip` and `ext-zlib` are now required by name.
- **The task that examines the files sent does not alert each time** (2026-12-25) — `MediasDepositsExamineCommand`, run every
  few minutes, ended on a failure at each run while the examiner was stopped.
  - `STATE_DIR`, a directory where the failure is remembered : it alerts once, then once every `ALERT_EVERY` seconds, an hour
    by default. Without the option, every run that fails alerts, as before.
  - An examiner whose service gives null is a library that takes no file by a link : the command does nothing and ends well,
    so that the same task may run on every instance. A missing option, or a service that is not set, is still refused.
- **The ceiling of a body, for a route with a name in its path** (2026-12-25) — the path of a route of `MaxBodySize` may hold
  `:name`, one segment : `/links/:token/files` receives a file, and `/links/:token/open` keeps the general ceiling.
- **The mails of a link that takes files** (2026-12-25)
  - The template of the invitation reads `deposit`, true when the link takes files : the words « shared with you » are wrong there.
  - `openUrl` of `MediaDepositNotifier` takes `{catalogue}` beside `{folder}`, for an application that opens a folder in its
    catalogue.
- **Who manages a folder decides of the files sent by its share links, and who made the link is told** (2026-12-25) — the last
  part of the deposits.
  - `MediaDepositsController`, a new controller, for who manages the folder — in a closed one, by a share that manages it :
    - `GET /medias/folders/{id}/deposits` : the files that are not in the folder, `pending`, `held` or `refused`, with `can` ;
    - `POST /medias/folders/{id}/deposits/{deposit}/admit` : lets in a file that is `held`. One with a virus never is : `409` ;
    - `DELETE /medias/folders/{id}/deposits/{deposit}` : removes one, but not while it is examined : `409`.

    A service (M2M) reads the list and decides of nothing. No route gives the content of such a file.
  - The journal names who let a file in (`depositAdmitted`) or removed it (`depositRefused`, `reason` = `removed`), under `user`.
    `MediaShareEvents::ofFolder()` left out all the lines of who reads it : it keeps what they decided. `ofShare()` leaves
    these lines out : it tells what was read.
  - `MediaDepositNotifier` sends one mail to who made the link, ten minutes after the last file, once all are examined :
    « 12 fichiers déposés », and what became of them. It reuses the template `media-closed`. One that does not leave is tried
    again for a day. `MediasDepositsExamineCommand` runs it, with the option `NOTIFIER`.
  - `MediaDepositDoctor`, given to `MediaDoctor` (`deposits`), alerts when files wait for more than 30 minutes, and checks the
    examiner itself with three files it makes : the EICAR test file, an encrypted archive, and one too deep to be opened.
    ClamAV calls the last two clean without `AlertEncrypted yes` and `AlertExceedsMax yes`. `mediaZipEntry()` writes them.
  - The `can` of a folder gets `deposits` (`MediaFolderCan::DEPOSITS`).
  - `MediaShareLinks::manages()` is public.
- **A visitor sends files by a share link, and each is examined before anyone reads it** (2026-12-24) — the third part of the
  deposits.
  - `POST /links/{token}/files` (`MediaSharePublicController::deposit()`) receives one file, under `file`, with the pass of the
    link. It answers `202` with the name, the type and the size of the file, `filesLeft` and `bytesLeft` ; never what is found
    in it. Refusals : `409` `linkFull`, `413`, `415`, `422`, `507`, and `503` without a waiting room.
  - `MediaDeposits` keeps the file apart, in its own collection and its own directory : no media, no list and no search
    holds it. The same file sent again by the same link is the same deposit, counted once. A deposit leaves after 30 days,
    whatever became of it.
  - `MediaDepositExaminer` asks the `MediaScanner`. A clean file becomes a media of the folder : `provenance` = `deposited`,
    `depositedBy` = the address of who sent it, `owner` = who made the link, no `author`. An infected one is refused. One the
    examiner could not look into is held, and so is an Office or OpenDocument file with a password, which an antivirus may
    call clean (`isLockedDocument()`, of `oihana/php-files`).
  - A clean file waits when its catalogue or the disk is full, or its folder is gone : it is tried again each hour. A file the
    examiner fails on is examined twice, then held : it never stops the others.
  - `command:medias:deposits:examine` (`MediasDepositsExamineCommand`), for a scheduled task, examines what waits. It fails when
    the examiner has not answered and a file has waited more than 30 minutes. Under PHP-FPM a file is examined right after the
    answer, with the option `MediaSharePublicController::AFTER_RESPONSE`.
  - `MediasTrashPurgeCommand` takes the option `DEPOSITS` : it removes the deposits past their day, and the files no record
    holds.
  - The journal gets `fileDeposited`, `depositAdmitted` and `depositRefused`, with `deposit` and `reason`.
  - `MediaShareLinks::takeFile()` and `giveBackFile()` count the files of a link in one exclusive writing.
  - `mediaMimeType()` reads the type of a file for the way in and for the deposits alike.

  A project gives the options `DEPOSITS` and `EXAMINER` to its controller ; the directory of the deposits must not be a storage of the media library. It
  needs the `reason` of `MediaShareEvent` of `oihana/php-schema` : without it, the reason of a refusal is kept and not served.
- **A file is examined by an antivirus** (2026-12-24) — the second part of the deposits : what will examine a file before
  anyone opens it.
  - `MediaScanner`, an interface : `scan()` says of a file that it is `clean`, `infected` or `unexamined`, with the name of
    what was found (`MediaScan`, `MediaScanVerdict`) ; `version()` tells that the examiner works, and what it knows. When it
    does not answer, breaks off or fails, `MediaScannerUnavailableException` : it is not a verdict, the file waits.
  - `ClamavScanner` asks ClamAV through the socket of `clamd`, `unix:///var/run/clamav/clamd.ctl` by default. The bytes are
    sent : the daemon needs no right on the file. A file is clean only when it was sent whole and the answer is exactly
    `stream: OK`.
  - An archive or a PDF with a password, and a file past a limit of ClamAV, are `unexamined`, never `infected`. A file above
    `maxBytes`, 25 MiB by default, is not sent, and is `unexamined` too.

  ⚠️ ClamAV answers `OK` for a file it did not examine whole, unless `clamd.conf` has `AlertExceedsMax yes` and
  `AlertEncrypted yes`. The library cannot tell that they are missing. ClamAV 1.4 has no such alert for an Office document
  with a password.
- **A share link may take files into a folder, and show nothing of it** (2026-12-24) — the first part of the deposits : the
  link and the page of who opens it. Sending the files comes next : no route takes any yet.
  - `POST /medias/folders/{id}/shares/links` takes `role`, `view` by default. With `"role" : "deposit"`, the link names its
    recipient (`email`), who opens it with a code sent by mail. `maxFiles` and `maxTotalBytes` cap what it takes, `PATCH`
    changes them ; the role never changes. A link made before has no role : it lets see, as it did.
  - Its author shares the folder **and** sends files into it himself, else `403`. The catalogue lets it by a rule of its
    security, `deposit`, `false` by default : it is apart from `external`, as such a link lets nothing out. A closed folder
    asks for `closed` too. The link is paused, `notAllowed`, when the rule is taken away or the catalogue archived.
  - `GET /links/{token}` tells the name of the folder, `mimeTypes`, `maxBytes`, `filesLeft` and `bytesLeft`.
    `GET /links/{token}/medias`, `…/medias/{id}/content` and `…/archive` answer `404`. A link that is full stays open, with
    nothing left.
  - `MediaDepositLimits`, the last parameter of `MediaShareLinks` : the largest file (20 MiB), the most files (200) and the
    most bytes (2 GiB) a link takes. Without it the library takes no file : a creation and a visit answer `503`,
    `unavailable`. Give it only where something examines what is sent.
  - The invitation has its own words and subject (`MediaShareLinkNotifier::DEPOSIT_SUBJECT`), and so does the mail to those
    who manage a closed folder (`MediaClosedChange::DEPOSIT_ADDED`, `DEPOSIT_REMOVED`, `DEPOSIT_RESUMED`).
  - `can.shareDeposit` on a folder tells whether the caller may make such a link.

  Every link is now served with its `role`, and with `files`, `bytes`, `maxFiles` and `maxTotalBytes`, null for one that lets
  see ; the page of a visitor gets `role` too. Nothing to migrate. It needs the `role` of the links of `oihana/php-schema`.
  ⚠️ A former version of the library does not know the key `deposit` : it no longer reads a catalogue whose security was
  written by this one.
- **A catalogue tells what is made on the spot in it** (2026-12-24) — taking sounds does not mean offering a microphone : a
  catalogue of music takes sound files and records none. `captures` lists what an application offers in a catalogue, in the
  order it shows them : a voice, a film, a photo, each with its longest duration, in seconds.
  - `"captures" : [ { "additionalType" : "voice" , "maxDuration" : 300 } , { "additionalType" : "photo" } ]` — a list, empty
    by default ; the same type is not named twice, and a photo has no duration. A duration not given is filled in : 300 for
    a voice, 60 for a film (`MediaCapture::DURATIONS`).
  - It is a rule of the catalogue : it changes with the right of the rules, by `POST` and `PATCH`, by the command
    (`--capture voice:300 --capture photo`, empty for none) and by an import.
  - It is served with the catalogues, and in the `catalogue` of a share. A catalogue written before gives an empty list :
    nothing to migrate.

  It says what to show, never what is taken : no file is refused for it, whatever its length. The types and the weight stay
  those of `mimeTypes` and `maxBytes`. New : `MediaCapture`, `MediaCaptureType`. It needs the `captures` of `oihana/php-schema`.
  A former version of the library still reads the catalogue, without its captures ; it refuses to import a file that holds
  some.

- **Who made a share link is told when someone else removes it** (2026-12-24) — a link removed by a manager of its catalogue
  stopped working without a word to who had made it, and who administers the links may now remove any of them.
  `MediaShareLinkRemovedNotifier` tells its author by mail : who did it, which link, and that its address opens nothing any
  longer.
  - The link is told by its name, else by who receives it, else by the folder or the media it opens. The name of a closed
    folder is left out when the author no longer manages it.
  - Nothing leaves when he removed the link himself, when his account is gone or disabled, or when a service removed it.
  - Those who manage a closed folder are still told of a link an administrator removes. When its author is one of them, he
    receives this mail only.
  - The mail leaves after the response when it can. One that does not leave is logged, and the link stays removed.
  - It takes the template `media-closed` by default.

  ⚠️ A project gives it to its controller as `MediaShareLinksController::REMOVED_NOTIFIER` : until then, nobody is told.
- **All the share links of the library are read in one list** (2026-12-24) — a share link was found from its folder, from its
  media, or by who made it. Nobody could tell which links are open to the outside, find what a person received, or remove the
  link of a folder that is gone. `MediaShareLinksAdminController::list()` reads them all, for a route such as
  `GET /medias/shares/links` :
  - It asks for a new capability, `MediaCapability::LINKS_ADMIN` (`PARAM:links.admin`), of a user : a service answers `403`.
    `MediaShareLinksController::delete()` takes it too, even for a link whose object or author is gone. It lets neither
    change a link nor read what it opens.
  - 25 links a page, 100 at most, the most recent first ; the filters, the facets and the sorts are those of the model.
    `?facetCounts=author` gives the names of the people.
  - The address of a link is served to who made it only. What lies in a closed folder is not named ; the closed folder itself
    is, to who holds `closed.admin`.
  - The state of a link is kept nowhere. `mediaShareLinkStateCondition()` filters it, `status` and `pauseReason`, and
    `mediaShareLinkStateExpression()` writes it in AQL, for that filter and for a facet (`Facet::EXPRESSION`).
    `MediaShareCollection` names the collections they read.
  - The rule is written in PHP (`MediaShareLinks::statusOf()` and `pauseOf()`) and in AQL : the two change together.
  - `mediaValueCondition()` holds what this filter and `mediaPublicationCondition()` share.

  ⚠️ A project declares the controller, its route and its permission, and gives the capability to a role : until then,
  nothing changes.
- **A media tells what its publication gives now** (2026-12-24) — a published media may be paused : its catalogue is not
  public, it lies in a closed folder or in the trash, its rights of use have ended. An application had to work it out from
  several fields, and could not filter on it. The records read by `MediasController` and `MediaAttachmentsController` now hold
  `publication`, one of `MediaPublication` :
  - `public`, read without a token ; `paused`, published and not read that way ; `none`, not published.
  - It is worked out when the record is served, never stored. The visitor of a share link does not receive it.
  - `mediaPublicationCondition()` is the filter of a model : `eq`, `ne`, `in`, `nin`, and a `400` for anything else.
    `mediaPublicationExpression()` writes the value in AQL, for that filter and for a facet (`Facet::EXPRESSION`).
  - The rule is written in PHP (`mediaPublication()`, over `mediaIsPublic()`) and in AQL : the two change together.

  ⚠️ It needs the property `publication` of `oihana/php-schema`, and `Facet::EXPRESSION` of `oihana/php-arango` for the
  facet.
- **A list of media names the people it counts** (2026-12-24) — `?facetCounts=author,owner` gave the `_key` of each account and
  its number of media : an application that offers to filter by person had to read the accounts itself, which its user may
  not be allowed to do. Each value now holds `givenName` and `familyName` too.
  - Both are `null` for the media sent by a service, whose value is `null`, and for an account that is no longer.
  - `MediaPeopleTrait` reads the names, in one query, only when a list counts people. `MediasController` uses it, for the list
    and for the trash ; without the users model, the facets are served as they were counted.
  - Only the names are served : the records of the list already give them to the same reader.
- **A media that is not an image is shown by a picture sent with it** (2026-12-23) — a PDF, a video, a sound or an archive had
  no thumbnail : the library showed the same icon for all of them. The application that sends a file may now join a picture
  of it, the first page of a PDF for instance.
  - The form of a sending takes a second file, `thumbnail`, optional. For an image made of pixels it is left aside : such a
    media shows itself.
  - `POST /medias/{id}/thumbnail` gives a media its picture, or another one, and `DELETE /medias/{id}/thumbnail` takes it
    away : `MediasController::postThumbnail()` and `deleteThumbnail()`, for who may change the media. The former picture is
    erased once no record holds it.
  - `MediaThumbnailer` never keeps the picture as it was sent : it is turned upright, made to fit in 1,280 pixels and written
    again as WebP, without the place, the date or the device it may tell. 10 MiB and 50 million pixels at most are taken.
  - The record gives the copies of the picture under `thumbnail`, at the sizes of its catalogue, as for a photo ; the
    address without a size stays that of the file. A share link shows them too : one that lets see only shows the picture of
    a file it does not give, and one with a limited number of downloads keeps the largest copy back.
  - A picture that cannot be used refuses the whole sending, `422` with the `reason` `thumbnail` : the file itself is not at
    fault, and can be sent again without it.
  - In the journal, seeing the picture of a document is not reading the document.
  - `MediaPurger::release()` erases a file no record holds, and `mediaAssertStorageRoom()` is the guard of the free room of a
    storage, taken out of `MediaRecorder`. The picture is not counted in the room of its catalogue.

  ⚠️ A project declares a `MediaThumbnailer`, gives it to its controller as `MediasController::THUMBNAILER`, and adds the two
  routes with their permissions. `companions` is now read with a media, to build its copies : `mediaThumbnails()` takes it
  out of the answer, so a controller that serves medias without it would show that list.
- **The files kept with a media go where it goes** (2026-12-23) — a PDF, a video or a sound has no picture of its own. The
  record of a media may now name, in `companions`, the files kept with it : first of all a picture that shows it. Such a
  file is neither lost nor left behind.
  - `MediaPurger` erases them with the media, each once no other record holds it.
  - `MediaDoctor` checks them as the file of the media, and no longer takes them for files no record holds. A missing one has
    its own alert : the media loses its picture, not its content. `FileIssue::$companion` tells its role, and
    `medias:doctor` prints it.
  - `MediaStorageMover` copies every file of a record before the record names the target. The records of a plan are counted
    once, whatever their files.
  - `MediaCopier` makes, keeps and prunes the copies of the picture of a media that is not an image.
  - New : `MediaCompanion`, `MediaCompanionRole`, `MediaPicture`, and two functions, `mediaHolderConditions()` — the records
    that hold a file, written three times before — and `mediaPicture()` — the image the copies of a media are made from.
  - The way in (`MediaRecorder`) writes `companions` itself : no sender gives it.

  ⚠️ An index on `companions[*].sha256`, beside the one on `sha256`, keeps the count of the holders of a file from reading
  every record of its storage.
- **A visitor is told how long a sound lasts, its waveform and the pages of a PDF** (2026-12-23) — the page of a share link
  showed a sound with a plain time bar, and a PDF without its number of pages, though the library now knows them.
  - Every file served to a visitor holds `duration`, `numberOfPages` and `peaks`, in a folder, in a search and for a link to a
    file ; null when nothing is known. `peaks` is null too for a file the page does not play, as on a link with a limited
    number of downloads.
  - The texts of a record stay out — its caption, its description, its keywords : the caption of a photo may come from the
    camera, and whoever shares the file may not have read it.
  - `MediaShareTreeTrait::SHOWN_FIELDS` lists the fields read of a media that is shown. `MEDIA_FIELDS` does not change : the
    archive of a folder is weighed without reading a waveform.

  ⚠️ The links already made serve them at once.
- **What the sender tells of a sound, of a video or of a PDF** (2026-12-23) — the media library measured the size of an image,
  and nothing else : a player did not know how long a sound lasts before loading it, nor how many pages a PDF has. The
  application that sends the file often knows ; it may now tell it, with five fields, all optional.
  - `MediaFacts` checks them : `duration`, in seconds, seven days at most ; `width` and `height` of a video, from 1 to
    16,384, both together ; `peaks`, the waveform, 1 to 1,000 numbers from 0 to 1, given as one text, its JSON ;
    `numberOfPages` of a PDF, from 1 to 100,000.
  - `POST /medias` and the sending through a property take them. A value that cannot be read answers `422` and names its
    field ; one that tells nothing of the type of the file is left aside. A record the rule `reuse` returns does not change.
  - `PATCH /medias/{id}` takes them too, with the right of the caption : `null` clears one, and a field that tells nothing
    of the type of the file answers `422`.
  - 🚨 They are declarations, never measures, and decide nothing : the size of an image is still the one measured, and a
    property that asks for a smallest width or height still refuses a video, whatever size is told.
  - `mediaFields()` reads `numberOfPages`, and `peaks` in the skin `full` only.

  ⚠️ To keep the waveforms out of its lists, an API declares both skins on its controller of the media, `default` for the
  lists and `full` for one record : a model asked without a skin serves every field.
- **The texts of the media library** (2026-12-23) — `finfo` reads the content of a file, and is often wrong about a text : a
  `README.md` or a `notes.txt` that holds an example of code was read as a script or a page, and refused ; a CSV written
  with semicolons was read as a plain text.
  - `mediaTextType()` : the name of the file tells the type of a text — `.md`, `.markdown`, `.txt`, `.log`, `.csv`, `.json`.
    The content must be text (`isTextFile()` of `oihana/php-files`), and a PDF, an RTF or an SVG stays one whatever its
    name. A page or a script under its own name is still refused.
  - The type told is kept only when the catalogue, the media library and the property the file is sent through all take it ;
    the type read stands otherwise. A catalogue of plain texts still takes a simple Markdown, as a plain text.
  - `MediaRecorder::record()` takes `$filename`, the name of the file where it comes from, which is not kept, and
    `$mimeTypes`, the types of the property ; the `name` of the record is read when the file has no extension. The
    sending of a file gives both.
  - `MediaTypes` knows two more types, `text/markdown` and `application/json`, of the family `document` ;
    `MediaTypes::TEXTS` lists the four texts. An instance that added one of the two by `[[medias.extraTypes]]` removes this
    entry : it is left out, and the diagnosis says it.
  - The page of a share link shows the texts : `viewable` is true for them, and a link that lets see only gives them to
    its page. They are still sent as `attachment` : a browser that opens their address saves them.
- **A visitor searches and sorts the media of a share link** (2026-12-23) — `GET /links/{token}/medias` listed one folder at
  a time, by name only : in a large folder, a file was found by opening every folder below.
  - `search` finds the media by their **name**, in the folder and in those under it, the closed ones and the trash left out.
    Each file says then the `folder` it lies in, its key and its name. The other texts of a record are never searched : the
    controller tells the model that a visitor holds no right, so the fields of its view that ask for one
    (`Search::REQUIRES`) are left out. **A field without `REQUIRES` is searched** : every field but the name must have it.
  - `sort` takes `name`, `created` or `additionalType`, reversed after a `-` (`MediaSort`). Without it, a search comes by
    relevance, and a folder by name, as before. The model must declare these sorts in its `AQL::SORTABLE` : one it does not
    declare is ignored.
  - Every file served to a visitor says its `additionalType`, in a folder, in a search and for a link to a file.
  - A sort that is not one of those, or a search that cannot be read, answers `422`, with `sort` or `search` as `reason`.
- **A search in the library holds 100 characters at most** (2026-12-23) — `GET /medias`, `/medias/count` and `/medias/trash`
  answer `422`, with `search` as `reason`, beyond `MediaSearchTrait::SEARCH_MAX_LENGTH`, or for a text that is not UTF-8.
- **`mediaDocumentFields()`** (2026-12-23) — the fields of a document as an array, whether its model reads it as a plain
  object or as an object of its class : neither its `@type` and its `@context`, nor the properties it does not hold.
  `MediaCatalogues`, `MediaStorages` and `MediaProperties` each had a method for it ; the export of
  `MediaCatalogueDestroyer` uses it too.
- **`MediaTypes::familyOf()`** (2026-12-23) — the family of a type of file, those an instance adds included ; else the one
  its wildcard tells ; null for a type of no family.
- **A share tells whether the caller reads its journal** (2026-12-22) — the shares of a folder or of a media did not say it,
  and the rule is not the one of their change : who manages a folder through a share reads the journal of all its shares,
  but changes only the ones they made. An application could not tell on which share to offer the journal.
  - `MediaSharesController` serves `can` on each share it answers — the two lists, a share made, changed or sent again :
    `MediaShareCan::EVENTS`, `can.events`, true when `GET /medias/shares/{id}/events` would answer `200`. Never on a share to
    a role, nor for its recipient. The objects, and the rights of the caller on each, are read once for a whole list.
  - `MediaShareJournalTrait` holds the rule, for the route and for the `can` : `readerOf()`, taken out of
    `MediaShareEventsController`, `shareReader()` and `readsJournalOf()`.

- **The journal of the shares keeps what a user reads through a share, and every reading in a closed folder** (2026-12-22)
  — the journal told what the visitors of a link did, never what a user who receives a share opens : who shares a folder
  could not know whether it serves, nor see a file of a closed folder opened from an address never seen before.
  - `MediaShareEventType::FILE_READ` (`fileRead`) : the file a user opens through `GET /medias/{id}/content` — its
    original, or the largest copy of an image, sent whole or from its first byte ; the smaller copies, a `304` and a piece
    further in the file write nothing. `MediaShareEventType::LINK_SIGNED` (`linkSigned`) : a signed link asked through
    `POST /medias/{id}/links`, which opens the file without an account — its asking is all the journal knows of it.
  - Both are written when the media lies in a closed folder, whoever reads it, or when the user reads it through the
    shares alone — neither by its catalogue, nor as its owner, author or contributor :
    `CatalogueRuleTrait::readJournaled()`. `MediasController` writes them with the option `EVENTS`.
  - `MediaShareEvents::writeOf()` : a line names the user (`MediaShareEventField::USER`, their `_key`) in place of a link,
    with the address the call came from — kept and served as the address of a visitor. It names no share : a user may
    hold a folder through a share to them and through a share to their role.
  - `MediaShareEventsController` serves `user` on each line — `_key`, `givenName`, `familyName`, null on a line of a link
    — and never serves to a caller the lines that name them : `MediaShareEvents::ofFolder()` takes `$except`.
  - `MediaShareEventsController::share()`, `GET /medias/shares/{id}/events`, reads the lines of the recipient of a share
    under its folder or its media (`MediaShareEvents::ofShare()`) : its author, who manages its object or the catalogue,
    who owns a media shared to be seen, who administers the closed folders on a closed folder. Its recipient is answered
    `403` ; a share to a role `422`, `reason` = `role`, since a line names a user and not the role they held.
  - `mediaResponseBytes()` : the bytes of the file a response gives, the whole of it for a piece — taken out of
    `MediaSharePublicController`, which uses it.
  - `MediasController::LINK_MEDIA_FIELDS`, which `content()` now reads too, holds the `width` and the `height` of the
    media, which tell its largest copy.

  ⚠️ The model of the journal needs an index on `[ user , startTime ]`, which `ofShare()` reads.

- **A folder tells who reads the journal of its links** (2026-12-22) — `GET /medias/folders/{id}/events` answers `200` to
  who manages the folder, and `can.share` is also true for who only reads it and may share it again : an application could
  not tell to whom it shows the journal.
  - `MediaFolderCan::EVENTS`, `can.events` : true when the caller manages the folder — the capability `manage.<key>`
    outside a closed folder, or a share that manages it —, by the rule of the route.
  - `MediaClosedFoldersController` : each closed folder it serves holds `"can" : { "events" : true }`, since who
    administers the closed folders reads the journal of each.
- **The journal of the shares** (2026-12-22) — who made a share link knew how many times it was opened and downloaded,
  never what, when, nor that someone tried ten wrong passwords.
  - `MediaShareEvents` : a line for each event of a link, in its own collection, never changed but to erase the address
    of the visitor, removed by an index TTL (`purgeAt`) — a year by default (`keepDays`), the address six months
    (`ipDays`). It keeps the keys of the link, the folder, the media, the catalogue and the path (`ancestors`), never a
    token, a password, a code nor the address of a recipient. A journal that cannot be written stops nothing.
  - `MediaShareEventType` : `linkOpened`, `fileDownloaded`, `archiveDownloaded`, `passwordRefused`, `codeRefused`,
    `codeSent`, `visitorBlocked` — once, at the first refusal of the window ; the display of an image writes nothing.
    `MediaShareEventField` names the fields and the filters.
  - `MediaSharePublicController` writes them with the option `EVENTS`, and the address of the visitor (`ClientIp`) ;
    `MediaShareLinkAttempts::attempt()` tells how many tries a link took in the window.
  - `MediaShareEventsController` reads them, the most recent first, by pages, filtered by `type`, `since` and `until` :
    `link()` for a link — its author, who manages its folder, who manages the catalogue ; `folder()` for a folder and
    what it holds — who manages it by a share, who manages the catalogue. Only who manages the catalogue receives the
    address ; who administers the closed folders reads their journal without the names of the media.
  - `MediasShareEventsForgetCommand` (`command:medias:shares:events:forget`) erases the addresses older than `ipDays` ;
    it counts only, without `--yes`.

- **A folder and a media tell the rules of their catalogue, and two refusals tell which rule refuses** (2026-12-22) — who
  shares a folder through a share does not always read its catalogue : he learnt its rules from a refusal only, and two
  refusals did not say which rule.
  - `linkRules` (`MediaProp::LINK_RULES`), `{ passwordRequired , canDownload }` from `MediaSecurity::linkRules()`, on a
    folder or a media whose `can.shareLink` is true : served only to who may make an ordinary link to it.
  - `can.createClosed` (`MediaFolderCan::CREATE_CLOSED`) on a folder : the caller may close a folder here, and the catalogue
    lets its folders be closed.
  - A link without a password, made or changed in a catalogue that asks one, is refused with
    `MediaShareRefusal::PASSWORD_REQUIRED` (`passwordRequired`, `422`) ; `password` stays for a password too short or too
    long.
  - A folder made or turned closed in a catalogue that keeps its folders open is refused with the reason `closedFolders`
    (`MediaSecurityField::CLOSED_FOLDERS`, `422`), where it had none.

  ⚠️ A client that read `password` for a missing password now receives `passwordRequired`.

- **Three more rules in the security of a catalogue** (2026-12-22) — a superadmin sets them for the whole catalogue, by
  `PATCH /medias/catalogues/{id}/security`, where each link and each folder said it alone. Their defaults keep what was
  done until now, and `MediaSecurity::toArray()` gives the six keys of the block.
  - `passwordRequired` (`false`) : a link that is not personal must have a password. One made without it, or losing it,
    is refused (`password`, then `passwordRequired` : see above). A link already made without one is paused,
    `pauseReason: "passwordMissing"` (`MediaSharePause::PASSWORD_MISSING`), until it is given one ; it is not resumed
    otherwise. A personal link, opened by a code, is not concerned.
  - `canDownload` (`true`) : when false, every link of the catalogue only lets see. A link made without a word of it lets
    see ; one asking to download, or capping its downloads, is refused (`downloads`). The links already made keep what they
    say, and let download again once the catalogue does : `MediaShareLinks::canDownload()` reads both, for the links served,
    for the visitor (`canDownload`, `downloadsLeft`, `archive`, the refusal `viewOnly`) and for the mail of a personal link.
  - `closedFolders` (`true`) : when false, a folder is neither made closed nor closed, answered `422` ; `can.close` of an
    open folder is `false`. A folder already closed stays so, and may be opened — then it stays open.

- **A paused share link tells why, and who answers for it** (2026-12-21) — a link served to who governs it
  (`MediaShareLinks::present()`) said `paused` for every reason alike : the application could not tell its user what
  happened, nor whether resuming the link would help.
  - `pauseReason`, one of `MediaSharePause` : `closed`, `trashed`, `notAllowed`, `authorDisabled`, `closedAgain` or
    `notManager`. One reason is given, the first true in this order ; the last two alone are lifted by resuming the link, so
    `canResume` is true only with them. Null when the link is not paused. `MediaShareLinks::pauseOf()` gives it, and
    `statusOf()` reads the same state : the two never disagree.
  - `vouchedBy`, the user who answers for a link to a closed folder — who made it there, or resumed it last —, joined as
    the `author` (`mediaAccountJoins()`), and null for a link whose object lies in no closed folder. After a resuming, the
    `author` still names who made the link ; `vouchedBy` names who resumed it.

  Who opens the link learns nothing more : the same `404` for every reason.

  ⚠️ `MediaShareLinks::FIELDS` reads `vouchedBy` as a join : the model of the links spreads `mediaAccountJoins()`, as it
  does for its `author`.
- **A personal share link may open a closed folder** (2026-12-21) — when the catalogue of the folder lets it, with `closed`
  (`MediaExternal::CLOSED`) in `security.external` ; none does by default. Who manages the folder makes the link, always
  personal. It opens the folder with what it holds, but not another closed folder that lies in it : the visitor is not told
  there is one. No link is made to a single file, or to a folder, that lies in a closed folder.
  - Someone who manages the folder answers for the link : who made it, or who resumed it. The link is paused as soon as he is
    disabled or manages the folder no longer, and each time the folder is closed again. The account of its author then no
    longer counts, and `orphans()` keeps the link while someone answers for it.
  - `MediaShareLinks::resume()` and `MediaShareLinksController::resume()` — `POST /medias/shares/links/{id}/resume` — : whoever
    manages the folder lets the link in again, at the same address. `409` with the reason `expired`, `exhausted`, `closed` or
    `paused` when the closing alone did not pause it. `canResume`, on every link, tells beforehand who may.
  - Who manages a closed folder reads, resumes and removes every link of it, as who manages the catalogue does elsewhere. Who
    administers the closed folders without reading this one lists its links and removes them, and does nothing else.
  - `can.shareCode` is true on a closed folder for who may make such a link, never on what it holds ; `can.shareLink` is false
    on both.
  - `MediaClosedNotifier::notifyLink()` : those who manage the folder are told by mail of a link an administrator removed ; and,
    when the catalogue asks for it with `security.notifyManagers`, false by default, of a link another of them made or resumed.
    New option of `MediaShareLinksController` : `CLOSED_NOTIFIER`.
  - `notifiesManagers`, on a closed folder, tells who may make a link to it whether the others would be told : he does not
    always read the catalogue. It is served to him only.
  - `closing` and the closed folders an administrator lists count the share links that open, under `links` : new option
    `LINKS` of `MediaFoldersController`, new argument of `MediaClosedFolders`.

  A link that is not personal still never opens a closed folder.

  ⚠️ `POST /medias/shares/links/{id}/resume` is a new route, to register with its permission. A folder keeps the date it was
  last closed, `closedDate`, never served.
  ⚠️ A former version cannot read a catalogue whose `security` holds `closed` or `notifyManagers` : take them out before going
  back.
- **A personal share link, opened by a code sent by mail** (2026-12-21) — a link that names the address of its recipient,
  `email`, is opened by him alone : he asks for a code, gets it in his mailbox, and types it.
  - The link takes no password, and its address never changes : another reader has another link. A refusal is `422` with the
    reason `email`. A catalogue lets such links out with `code` (`MediaExternal::CODE`) in `security.external`, apart from
    `link` ; none does by default. `can.shareCode`, on every folder and media, tells who makes one.
  - `MediaShareLinkCodes` : six digits, good for a quarter of an hour (`[medias.shares]`, `codeTtl`), used once. Another code
    replaces the former one ; five wrong tries make it fall. A link sends one a minute, and five an hour. Memcached keeps a
    seal of the code, signed with the secret of the links, never the code.
  - `MediaShareLinkNotifier` : the invitation (`media-share-link`), sent when `notify` asks for it with the words of
    `message`, and the mail of the code (`media-share-code`), which names neither the folder nor the file. New variables :
    `code` and `expirationMinutes`.
  - `MediaShareLinksController` takes `email`, `notify` and `message` when a link is made ; `notify()` —
    `POST /medias/shares/links/{id}/notify` — sends it again, for its author. A link that opens nothing now answers `409` :
    `expired`, `exhausted` or `paused`. The link tells what became of its mail : `mailStatus` and `notified`. A new address
    (`renew()`) forgets them, and makes the code and the passes fall. New options : `NOTIFIER` and `AFTER_RESPONSE`.
  - `MediaSharePublicController::code()` — `POST /links/{token}/code` — sends a code, before it answers : `502` when the mail
    did not leave. `get()` tells `codeRequired` and the address, partly hidden (`maskEmailPartially()` of
    `oihana/php-masking`, now required) ; `open()` takes `code`. A wrong, an ended and a used code answer the same `401`, with
    the reason `code`. New options : `CODES` and `NOTIFIER`. Without them, or without Memcached, `503`.
  - `AuditLog::PATH_SENSITIVE_FIELDS` : the fields of a body left out of the audit on some paths only, as the address of a
    recipient.

  ⚠️ The new route of the visitor is kept out of the authentication, of the audit and of the log as the others are. The links
  already made do not change ; the answer to a visitor holds `codeRequired`, false for them.
- **A share link lets see only, caps its downloads, and gives a whole folder in an archive** (2026-12-21) :
  - `canDownload` : false, the visitor sees the images, the sounds, the videos and the PDF, and saves nothing — `403`
    with the reason `viewOnly`. It is a sign, not a lock : what a browser shows can be saved.
  - `maxDownloads` : after so many downloads the link opens nothing any longer (`exhausted`, `404` for the visitor). The
    last one is checked and counted in one writing, before the file is sent : visitors who ask at the same instant never get
    more than the cap. The file is sent whole, without `Range` ; a download cut on the way counts, one that was not sent is
    given back. Without `download=1` such a link gives only the smaller copies of an image, `403` with `downloadOnly` for
    the rest. Raising the cap opens the link again. `MediaShareLinks::takeDownload()` and `giveBackDownload()` replace
    `downloaded()`, which lost one of two downloads made at the same instant.
  - `MediaSharePublicController::archive()` : the folder shared, or one under it, in a zip, sent while it is made and never
    written on the disk (`MediaArchiver`, over `ZipStream` of `oihana/php-files`). An image goes as its largest copy, as
    it is read ; two names that differ only by their case are numbered ; one download counted, whatever it holds. Beyond
    `[medias.shares]` `archiveMaxBytes` (500 MiB) or `archiveMaxFiles` (1 000), `413` with `archiveTooLarge`, which
    `list()` says beforehand under `archive`.
  - The visitor is told `canDownload`, `downloadsLeft`, and for each media `viewable`. New reason of refusal for who
    shares : `downloads`.
  - `GeneratorStream` : the body of a response made while it is sent.
  - `mediaArchiveName()`, `mediaArchivePaths()`, `mediaCopyName()`, `mediaFileName()`, `mediaIsShown()` and
    `mediaLargestSize()`.

  ⚠️ `MediaSharePublicController` asks for an archiver (`ARCHIVER`), and its new route is kept out of the authentication and
  of the audit as the others are. The links already made let download, without a cap.
- **A folder or a media is shared by a link, with someone who has no account** (2026-12-21) — a link lets see and
  download, nothing more. It always has an end, may have a password, and an object has as many as its sharers make.
  - A catalogue lets nothing out unless its `security` says so (`MediaSecurity`) : `external`, the ways out it lets
    (`MediaExternal::LINK`), and `maxExpires`, which only shortens the longest a link lasts. It changes by
    `MediaCataloguesController::security()` — `PATCH /medias/catalogues/{id}/security` —, protected or not, with the right
    of that route and no other ; `can.security` tells who holds it.
  - `MediaShareLinks` : makes, changes, serves, opens and removes the links. A link opens nothing, without being removed,
    while its object is closed or in the trash, its catalogue lets nothing out, or the account of its author is disabled
    or gone. A media that moves loses its links ; `forget()` removes those of a deleted object.
  - `MediaShareLinkSigner` : the address of a link is made again from its record and from the secret of the configuration
    (`[medias.shares]`, `linkSecret`, `linkUrl`, `expires`, `maxExpires`, `passTtl`) : the base holds nothing that opens a
    link. Without a secret no link is made, `503`, and none opens.
  - `MediaShareLinksController`, for who shares : `list()`, `post()`, `patch()`, `renew()`, `delete()` and `mine()`. The end
    is bounded by the configuration, by the catalogue and by the share the caller holds. The address is served to the
    author of the link only. New reasons of refusal : `notAllowed`, `password` and `name` (`MediaShareRefusal`).
  - `MediaSharePublicController`, for the visitor, on routes that ask for no identity : `get()`, `open()`, `list()` and
    `content()`. One `404` for a link unknown, removed, ended or paused. The password gives a pass, sent in
    `X-Share-Pass` ; after ten wrong ones in a quarter of an hour the link answers `429` (`MediaShareLinkAttempts`, with
    Memcached). An image is read through its copies, never its original when the catalogue makes some ; a drawing (SVG) is
    always saved, never shown. Neither the catalogue, the author, the keywords nor the path above the folder shared are
    served.
  - `can.shareLink` on every folder and media ; `MediaMover` (`links`) removes the links of a media that moves,
    `MediaDoctor` (`shareLinks`) counts those whose object or author is gone, and `command:medias:trash:purge`
    (`MediasTrashPurgeCommand::LINKS`) removes those ended for thirty days.
  - `mediaContentDisposition()` takes `$attachment`, which has the browser save a file whatever its type. The reading of a
    file leaves `MediasController` for `MediaFileTrait`, its behaviour unchanged.

  ⚠️ An instance keeps the routes of the visitor out of its authentication, and their addresses out of its audit : the
  token is in the path. An instance that declares none of this is unchanged, but for the new keys of
  `can`.
- **The closed folders are administered without being read** (2026-12-21) — a closed folder whose last manager is gone
  was out of reach of the API. `PARAM:closed.admin` (`MediaCapability::CLOSED_ADMIN`), held by a user, never a service :
  - `MediaClosedFoldersController` : `list()` and `get()` tell each closed folder — name, catalogue, path, `medias`,
    `folders`, `bytes`, `trash`, `managers` (`MediaClosedField`) —, those nobody manages first, never the name of a
    file ; `empty()` puts what it holds in the trash, once the body copies the name of the folder (`422`, `reason` =
    `confirm` otherwise). The folder, its folders, its shares and a closed folder under it stay.
  - `MediaSharesController` : he reads, adds, changes and removes the shares of a closed folder, not of what it holds.
    Sharing it with himself, or changing his own share, answers `403`, `reason` = `self` (`MediaShareRefusal::SELF`).
    `MediaShareRecipientsController` answers him.
  - `MediaClosedNotifier`, option `CLOSED_NOTIFIER` of both controllers : those who managed the folder are told by mail
    what he did, after the response when it can wait. Template `media-closed`, variables `MailVariable::ACTOR_NAME` and
    `CHANGE`. Without it, nobody is told.
  - `MediaDoctor` takes the closed folders (`closed`) : one that no active user manages is an alert, and
    `command:medias:doctor` names it (`MediaDiagnosis::$unmanaged`).
  - New : `MediaClosedFolders`, `MediaFolders::closed()`, `weigh()` and `sweep()`, `MediaShares::managers()` and `user()`.

- **A media names its catalogue** (2026-12-21) — `inCatalogue` : its key, its name, its labels and its color, on every media
  served (`mediaInCatalogue()`). A media is read by its owner, its author, a contributor or through a share without its
  catalogue being read : the key alone could not be shown to him. The names come from the register, without a query.
  `catalogue` stays the key.
- **A folder of the media library can be closed : only the users it is shared with, one by one, enter it** (2026-12-21) —
  until now, whoever read a catalogue read all its folders.
  - `PATCH /medias/folders/{id}` takes `closed`, and `POST` makes a folder closed. It asks for the capability
    `manage.<catalogue>` — and, to open the folder again, a share that manages it too ; a service closes nothing. Who
    closes a folder receives the share that manages it, without an end. `GET /medias/folders/{id}?closing=true` tells him
    before what it would hide (`MediaClosing`).
  - What it holds keeps the key of its closed folder, `closedIn` : in it, neither a catalogue, a role, a share made above or
    below, nor being the owner opens anything. The capability `manage` still adds to a share that manages the folder. To
    any other caller, a closed folder answers as one that is not there. Folders and media are served with `closedIn`
    (`_key`, `name`), a folder with `closed` and `can.close`, and the folders of a path with `closed`.
  - The shares it no longer allows are kept, `paused` (`MediaShareStatus`), left out of `GET /me/shares`, and hold again
    once the folder is opened. A closed folder is shared by who manages it, with users only ; its last share that manages it
    without an end stays (`409`, `lastManager`), and what it holds is not shared apart (`409`, `closed`).
  - Its media are not read at the public address, published, nor linked to a resource (`409`, `closed`) ; the media already
    linked are hidden from the record of the resource, and their links kept. A signed link made before the closing no longer
    opens, and a new one lives `MediaLinks::$ttl` at most. A duplicate is looked for apart in each closed folder. A media
    restored goes back to its closed folder, never to the root, and a closed folder whose trash holds media is not removed
    (`409`, `trashed`).
  - The diagnosis lists the wrong marks (`MediaFolders::misplaced()`), and each is an alert.
  - ⚠️ An application that serves the folders must give `MediaFolders` its `$atomic` — a transaction that holds the
    folders, the media and the shares as `exclusive` —, without which closing throws ; index `closedIn` on the folders and
    the media ; and give `MediaDoctor` its `$folders` to check the marks. Nothing is to migrate : a record without
    `closedIn` lies in no closed folder. A controller that uses `CatalogueRuleTrait` reads one more condition.

- **The mail of a new share leaves after the response, and a share tells what became of its mail** (2026-12-21) — `POST`
  on the shares of an object answered once the mail had left : a slow mail server kept the caller waiting, up to PHP's
  `default_socket_timeout` at each step of the exchange.
  - `oihana\api\init\AfterResponse` keeps the tasks a request leaves for after its response, and runs them once PHP-FPM
    has handed it over (`fastcgi_finish_request()`) ; the session is closed first, a task that fails is logged. Outside
    PHP-FPM a task runs at once. ⚠️ The entry point of the application must call `run()` after `$app->run()`.
  - `MediaSharesController::AFTER_RESPONSE` sends the mail of a new share so. Without the option nothing changes. A mail
    sent again (`POST /medias/shares/{id}/notify`) still leaves before its response, `200` or `502`.
  - A share is served with `mailStatus` (`MediaShareMailStatus`) : `pending`, `sent`, `failed`, or `null` when no mail
    was asked. `notified` stays the date of the last mail that left. A mail that waits for more than five minutes is said
    `failed`. `MediaShares::markMail()` replaces `markNotified()`.
  - `[smtp] timeout` (`Config::TIMEOUT`) : the longest each step of the exchange with the mail server lasts, in seconds.
    `buildSmtpDsn()` gives it to the transport, for every mail ; without it, nothing changes.
- **A share tells what its catalogue takes** (2026-12-21) — the `catalogue` of a share holds `mimeTypes`, `maxBytes` and
  `photoData.location` besides its name : whoever sends a file through a share may not read the catalogue, and learned
  its rules from the refusal only.
- **`GET /me` tells the permissions the roles of the caller inherit** (2026-12-21) — when every role inherits from a base
  role, only Casbin knew it : the caller was let through, but the `permissions` of his roles did not show why, and a client
  that builds its menu from them hid what he may open. With `MeController::BASE_ROLE` (the name of the base role) and
  `MeController::ROLES_MODEL`, the answer holds `inheritedPermissions`, of the shape of `permissions` : those of the base
  role that neither the caller nor one of his roles holds on their own. Empty when nothing more is inherited ; absent when
  the user is read without `roles` — the caller may not read them, or has none —, or when the base role is not found (a
  warning is logged). `roles`, `permissions` and
  `GET /users/{id}` do not change, nor does anything without the two options. Needs an `oihana/php-schema` that has
  `User::$inheritedPermissions`.
- **A share, and the ownership of a media, open the writing** (2026-12-21) — until now every gate of the writing read
  the capabilities of the catalogue only : the role of a share changed nothing, and an owner could not throw away his
  own file. `MediaAccess` says what a caller may do with a media or a folder from every source at once, the strongest
  winning, and both the routes and the `can` map read it : a record never promises what a route refuses.
  - A share `contribute` sends into the folder and makes folders in it, changes the files he owns and the folders he
    made — every one with `allFiles` — ; `manage` does what a manager of the catalogue does, on what is shared. The
    folder shared itself is renamed, never moved nor removed, through its share. The root of a catalogue takes the
    capability. Changing a media of catalogue, publishing, the rights of use, the position, the original and the links
    to the resources stay with the capabilities.
  - The `owner` of a media changes, files, throws away, restores, erases and shares (`view`) it, without reading its
    catalogue ; its `author` and its `contributor` change its record. Only a manager gives it to another owner.
  - Sharing through a share : up to `manage` with `manage`, up to `contribute` with `contribute` and `canShare` ; never
    an option the share does not hold (`403`, `tooMuch`), nor an end after its own (`422`, `expires`) — which is the
    default. Through a share, one changes and removes the shares he made only. They stay when his own ends or is
    removed. `MediaShares::create()` and `update()` take these bounds, `$offers`.
  - With the rule `reuse`, a file sent through a share and already held by a record the sender does not read gets a new
    record : nothing is told of the other (`MediaRecorder::record()`, `$reusable`). With the capability, as before.
  - `MediaShareRecipientsController` takes the option `shares` : whoever shares through a share, or owns a media, reads
    the directory too.
  - `MediaShareRights` keeps what each share gives, a `MediaShareGrant` (role, `allFiles`, `canShare`, end), instead of
    its end only : its constructor takes them.
  - The records answered by a sending, a change or a restoration carry `can` too, and their path cut, as those of a
    list. The accounts served as documents are read : `can.share` was false for the owner of a media.
  - Nothing changes for a caller who holds the capabilities of the catalogue.
- **`auth:roles:permissions` — list, give or take away the permissions of a role from the console** (2026-12-20) —
  `AuthRolesPermissionsCommand`, three actions : `list <role>` (its own permissions, and how many more it inherits
  from the base role), `grant <role> <permission…>` and `revoke <role> <permission…>`. A role is named by its name,
  its key or its identifier ; a permission by its `subject` or a shell pattern (`articles:*`) — `*` alone is refused.
  Nothing is written without `--apply`, nor with it until confirmed, or `--yes` : out of a terminal, `--apply` alone
  writes nothing. An unknown role, a pattern that names no permission and the role `superadmin` are refused before
  anything is written. The edges are written by the edges model, which tells the Casbin sync (`CASBIN_SYNC`) : the
  rules follow at once ; without the sync, nothing is written. With `BASE_ROLE`, a permission the base role holds is
  said to be received from it. A run that wrote leaves one trace in the audit (`AUDIT_LOGS_MODEL`) : `AddAction` or
  `DeleteAction`, the event `roles.permissions.grant` / `.revoke`, the account of the server that ran it
  (`processUserName()` of `oihana/php-core`), the method `CLI`, the resource `roles` and the key of the role, the
  subjects written ; purged after `PURGE_AFTER` days, as the traces of the API.
- **`AuditResource::ROLES`** (2026-12-20) — `roles`, the resource of the routes `/roles/…` and of the traces of
  `auth:roles:permissions`.

- **Every role inherits from a base role, rebuilt with the rules** (2026-12-20) — `AuthSyncPoliciesCommand::BASE_ROLE`
  names the role every other role inherits from (none by default). `auth:sync:policies` writes one Casbin grouping
  per role, `g, <role>, <base role>, <domain>`, the base role left out, and `auth:policies:doctor` compares them as
  any other rule : a role is given every permission of the base role, those it holds now and those it will hold. A
  base role named but held by no role stops the rebuild before `rbac` is touched, and the doctor checks nothing.
- **Reserved keys of the catalogues** (2026-12-20) — `MediaCatalogues` takes `$reserved`, the keys no new catalogue
  takes (none by default) : a client may use one for a page of its own beside those of the catalogues. `create()` and
  the route `POST /medias/catalogues` refuse it, `422` with the reason `reserved` (`MediaCatalogueRefusal::RESERVED`) ;
  `import()` refuses a new catalogue of such a key, and writes nothing. The key of a catalogue never changes : a
  catalogue that has it already is kept, and imported as any other.
- **The labels of a role a share is made to** (2026-12-20) — a share made to a role serves its recipient with
  `alternateName`, the labels of the role, next to `name` : a recipient who may not read the roles names it.
- **`MediaSharesController::NOTIFY`** (2026-12-20) — the name of the method that sends the mail of a share again, for
  the `Route::METHOD` of `POST /medias/shares/{id}/notify`, as `MediasController::LINK` names its own.
- **A share tells its user by mail, and the caller finds whom to share with** (2026-12-20) — `MediaShareNotifier`
  sends the mail of a share to its recipient, a user — never the members of a role : who shares, what (a folder or a
  file, by its name), with which role, until when (the day, in the locale and the timezone given), the words of the
  sender and a link to the share in the application (`openUrl`, `{share}` its key). The template, the subject, the
  names of the objects and of the roles are options ; the template reads the new variables of `MailVariable`
  (`sharerName`, `objectLabel`, `objectName`, `roleLabel`, `expiresOn`, `message`, `openUrl`). A mail that does not
  leave is logged as a warning, and the share is kept. `POST` of a share takes `notify` (a boolean, false by default)
  and `message` (500 characters at most, never stored) : with a role, `422` (`reason` : `notify`) ; words without a
  mail, or too long, `422` (`message`). `POST /medias/shares/{id}/notify` sends the mail again, with new words, to
  whoever may change the share : a role `422`, an ended share `409` (`expired`), a mail that does not leave `502`. A
  share is served with `notified`, the date its last mail left, `null` when none did ; without the option `notifier`
  of `MediaSharesController`, no mail leaves. `GET /me/shares/{id}` (`MeMediaSharesController::get()`) reads a share
  the caller receives, himself or through a role, ended or not ; the share of another answers `403`
  (`notRecipient`) and says nothing of it. `MediaShareRecipientsController` is the directory of the recipients :
  `GET /medias/shares/recipients?search=` finds, by their names, without case nor accents, the users — not the caller,
  not the disabled ones — and the roles — but those of the option `hiddenRoles` — a caller may share with, with their
  names only (`type`, `limit` up to 50) ; it answers `403` to a caller who may share nothing (no capability to send
  into a catalogue nor to manage one). `MediaShares` gains `emailOf()`, `isFor()`, `markNotified()` and
  `recipientOf()`.
- **What a share opens is read** (2026-12-20) — the controllers of the media, of the folders and of the media of a
  resource read the shares (their option `shares`, a `MediaShares`) : a caller who does not read every catalogue reads
  too the folders shared with him, or with one of his roles, and all they hold at any depth, the media shared, and the
  media he owns, wrote or contributed to. The rule is written one branch per folder shared
  (`@<bind>Folder0 IN doc.ancestors[*]`) so that every branch reads an index ; a caller who reads every catalogue keeps
  the rule of before, word for word, and so does a controller without the shares. `MediaShares::grants()` reads, once,
  what the shares of a user open, as a `MediaShareRights` : the folders and the media shared, each with the ends of its
  shares. A record read through a share only is served with its path cut from the folder shared downwards, and
  `ancestorsTruncated: true`. Every media and every folder is served with `can` (`MediaCan`, `MediaFolderCan`), what
  the caller may do with it — from the capabilities of its catalogue and its owner : the shares open nothing more to
  write yet. A signed link to a media read through a share only expires at the latest end of the shares that cover it :
  later answers `422` `tooLong`, and without `expires` the link lives until then at most. The trash lists too what the
  caller reads through a share or as its owner.
- **The shares of the media library** (2026-12-20) — a folder, and all it holds, or a media, opened to a user or to
  every user of a role, with a role : `view`, `contribute` (with `allFiles` and `canShare`) or `manage`, and an end
  maybe (`expires`). A share is an edge from the object to its recipient, one per object and recipient
  (`MediaShareEdges`, which a deleted end takes with it through `OnDeleteVertex`). `MediaShares` makes, changes, reads
  and removes them : it checks the recipient (known, not disabled, not the author), the rights, an end to come within
  the longest a share lasts — and its default —, and never a role above the one of the author ; a refusal is a
  `MediaShareRefusedException` with its reason (`MediaShareRefusal`). `MediaSharesController` serves the shares of an
  object (`GET` and `POST` on a folder or a media, `PATCH` and `DELETE` on a share) to whoever manages its catalogue,
  and to the owner of a media on it, in `view` only ; `MeMediaSharesController` serves the shares a user receives,
  himself or through his roles, which still hold. Each share is served with its ends named and its state (`active`,
  `expired`). `MediaMover::move()` removes the shares of a media that changes of catalogue ; the purge of the trash
  (`MediasTrashPurgeCommand`, option `shares`) removes those ended for longer than they are kept. Reading or writing
  through a share is not part of it : a share opens nothing yet.
- **The path of a media and of a folder, `ancestors`** (2026-12-20) — the keys of the folders above it, from the root
  of its catalogue to its parent (`[]` at the root), written by the API only : at the making of a folder, at the
  sending of a file, when a media or a folder changes of folder, when a media changes of catalogue
  (`MediaMover::move()`), and when a media comes back from the trash to the root. A folder that moves carries the path
  of everything it holds, at any depth, the trash included — one reading and one writing all or none by collection,
  with no `modified` changed (`MediaFolders::carry()`). `MediaFolders::ancestorsOf()` gives the path of what lies in a
  folder in one reading — a folder written before the paths were kept climbs to the root as before —, and
  `isWithin()` now reads it. The path is served as a join, in its order : `mediaFolderJoins()`, which a model of the
  media and of the folders spreads in its `AQL::JOINS` beside `mediaAccountJoins()` ; a key no folder holds any longer
  is served as stored. `MediaFolders` takes models that list and write several documents (`ListModel`,
  `UpdateManyModel`). The paths of the records already stored are an affair of the API that installs it.
- **Who sent a media, and which service** (2026-12-20) — a file sent (`POST /medias`, the sending through a property of
  a resource) is given `owner` and `author`, the `_key` of the user who sends it, and `service`, the `_key` of the
  service (M2M) that sends it, read from the `ServiceCall` of the request once its token is verified — a service is
  neither the owner nor the author of a file. A folder made gets `service` too. `service` never changes : a change that
  names it answers `422`. `MediaProp::SERVICE`.
- **`PATCH /medias/{id}` changes the accounts of a media** (2026-12-20) — `owner` and `author`, the `_key` of a user or
  null, and `contributor`, a list of `_key` of users (`[]` or null clears it ; the empty and repeated keys are left
  out). A key no user holds answers `422`, as does a value that cannot be read. `MediasController::ACCOUNT_FIELDS`.
  Like every change of a media, it asks for the capability that manages its catalogue.
- **`mediaAccountJoins( $users , $services )`** (2026-12-20) — the joins of the accounts a record of the media library
  names, to spread in the `AQL::JOINS` of its model : a user is served as `_key`, `givenName`, `familyName` — never
  its email —, a service as `_key`, `name` ; a key no account holds any longer is read null.
- **`MediaAccountTrait`** (2026-12-20) — `account()`, the `_key` of the user who calls (null for a service), and
  `service()`, the `_key` of the service that calls once verified. The controllers of the media, the folders, the
  links, the catalogues and the properties use it ; they take the users model under `usersModel` and the
  `ServiceCall` under `serviceCall`.

- **`MediaCatalogueRights::withdraw()`** (2026-12-20) — the reverse of `grant()` : removes the capabilities a
  catalogue no longer receives — the one that publishes, from a catalogue that is not public — with every edge that
  gives them to a role, a policy, a user or a service ; returns the subjects removed, `[]` when there is none. Called
  by `PATCH /medias/catalogues/{id}` each time the body says `public: false`, by `command:medias:catalogues change
  --public false`, and by `import --yes` for each catalogue updated that is not public (traced as
  `medias.catalogues.rights.withdraw`). Made public again, a catalogue receives the capability anew, given to the roles
  of the rights only. Its media published keep their date : they are read without a token again once it is public.
- **The labels and the colour of the holders of a catalogue** (2026-12-20) — `GET /medias/catalogues/{id}/access`
  serves, for each role, its `alternateName` (every language) and its `color`, and for each policy its `color` ; a
  field a holder does not have is `null`.
- **`can.restore` of a catalogue** (2026-12-19) — `MediaCatalogueCan::RESTORE` : the capability `manage.<key>`, the
  route `POST /medias/catalogues/{id}/restore` (`MediaCataloguesController::ROUTE_RESTORE`), on a catalogue that is not
  a system catalogue. `can.archive` now says the archive only, as it always checked the route `…/archive` alone : a
  caller who holds one route without the other is described as he is. Neither looks at whether the catalogue is
  archived — `active` says it.
- **The Cross-Origin-Resource-Policy by path** (2026-12-19) — `SecurityHeaders::CORP_PATHS` maps the beginning of a
  path to its own value ; the longest beginning that matches wins, every other path keeps `CORP_POLICY`. A route that
  serves public files, read without a token, may take `cross-origin` — shown on any site — while the rest of the API
  keeps `same-site`. A beginning that is not a path, or a value that is not a `CrossOriginResourcePolicy`, is left out.
  The key of the configuration is `SecurityConfigTrait::PATHS` (`[security.headers.corp.paths]`). Without it, nothing
  changes. `SecurityHeaders::buildOverrides()` takes the request as an optional second argument.
- **Who holds the capabilities of a catalogue** (2026-12-19) — `MediaCatalogueRights::holders()` and
  `MediaCataloguesController::access()`, for a route `GET /medias/catalogues/{id}/access`. Its answer gives the key of
  the permission of each capability (`permissions`, null for one not written — `publish` of a catalogue that is not
  public), then who holds them, each with the capabilities he holds (`rights`) : the `roles`, the `policies` with the
  services that carry them (`services`), the `users` and the `services` that hold one directly. A client gives or takes
  back a capability with the routes of the roles, the policies, the users and the services, with that key.
  - **`blocked`** — a role that holds a capability of the catalogue but cannot read the media library (the route that
    lists the media) is `blocked : true` : its capabilities open nothing.
  - **The rights** — the route, and the capability `manage.<key>` of the catalogue : `404` for a catalogue the caller
    cannot read, `403` for one he does not manage. An archived catalogue is read. `can.access` says it of each
    catalogue (`MediaCatalogueCan::ACCESS`).
  - `MediaCatalogueAccess` names the fields of its own (`blocked`, `rights`) ; the others are those of the schema.
- **`RoleName::ADMIN`** (2026-12-19) — the name of the role of the administrators, `admin`.

- **The order of the catalogues, in one call** (2026-12-19) — `MediaCatalogues::order()` and
  `MediaCataloguesController::order()`, for a route `PUT /medias/catalogues/order` and its body
  `{ "catalogues" : [ keys… ] }`. The `order` of the active catalogues becomes 1, 2, 3… in the order given, **all of
  them in one writing, or none** : the model of the catalogues is now an `UpdateManyModel` too (`oihana/php-models`),
  whose `updateMany()` (`oihana/php-arango`) updates them in one AQL query. Before, a client changed the order with one
  `PATCH` per catalogue, and a failure midway left it half written.
  - **The refusals** — nothing is written on one, and `MediaCatalogueOrderRefusedException` names the keys at fault
    (`MediaCatalogueOrder`). A caller who does not manage every active catalogue (`manage.<key>`) answers `403`,
    `reason: "manage"`, naming no key. An order that cannot be read — not a list, an empty one, a value that is not a
    key, a key sent twice — `422`, `reason: "invalid"`, the keys sent twice in `duplicates`. Keys that are not exactly
    those of the active catalogues `409`, `reason: "catalogues"`, with `unknown`, `archived` and `missing`.
  - **The answer** — the active catalogues in their new order, as `GET /medias/catalogues` gives them.
  - **An archived catalogue** is not ordered, and keeps its `order`.
  - **The route** names the method by `MediaCataloguesController::ORDER`, as it does `ARCHIVE` and `RESTORE`.
- **A catalogue opened again comes last** (2026-12-19) — `MediaCatalogues::restore()` gives it the greatest `order`
  of the active catalogues plus one : its former rank may have been given to another since. A catalogue open already
  keeps its rank. It holds for the route `/restore` and for the command.
- **The types of file the media library takes** (2026-12-19) — `MediaTypes`, the white list every catalogue chooses
  from : a type outside it is refused, whatever the catalogue says.
  - **The repertoire** — `MediaTypes::REPERTOIRE`, the same on every instance, by family (`MediaFamily` : image,
    document, audio, video, archive) : 33 types, each with its extensions (`MediaType`).
  - **The configuration** — `[[medias.extraTypes]]` adds types (`mimeType`, `family`, `extensions`) ; `[medias] types`
    narrows the list to the types and wildcards named, and never adds ; absent, every type is kept. A type of
    `MediaTypes::DENIED` (pages, scripts, programs, installers, documents with macros) is never added. An entry that
    cannot be read is left out and said in `MediaTypes::$issues`.
  - **The wildcards** — only `image/*` (never SVG), `audio/*` and `video/*`, each covering the types of the list.
  - **What the server reads** — `MediaTypes::readable()` : for an image made of pixels, whether its ImageMagick opens
    the format (`Imagick::queryFormats()`) ; true for the other types.
  - **The refusal of a catalogue** — `create`, `change`, `import` and the routes refuse a catalogue that names a type
    the list does not hold : `MediaCatalogueRefusal::MIME_TYPES`, with the types refused in
    `MediaCatalogueRefusedException::$mimeTypes` ; a route answers `422` with `reason: "mimeTypes"` and `mimeTypes`.
    Only the types sent are checked.
  - **The refusal of a file** — `MediaRecorder` refuses a file whose type the list does not hold
    (`MediaRejection::TYPE_NOT_ALLOWED`), even when its catalogue still names it.
  - **The route** — `MediaTypesController::list()` gives the list of the instance : by family, each opened by its
    wildcard and the types it covers ; each type with its `extensions`, `pixels` and `readable`.
  - **The console** — the action `types` of `medias:catalogues` shows every type known, its family, extensions,
    pixels, whether the server reads it and whether the instance keeps it ; then the wildcards and the issues.
  - **The diagnosis** — `MediaDoctor::alerts()` tells the issues of the configuration, and each catalogue naming a
    type the list does not hold.
  - `MediaCatalogues`, `MediaRecorder` and `MediaDoctor` take the `MediaTypes` as their last argument ; every type
    of the repertoire when omitted.

- **The color of a catalogue and of a storage** (2026-12-19) — `color`, already on `MediaCatalogue` and
  `MediaStorage` through `HasProtectedResource`, is now read, written and given : `#RRGGBB`, in capitals or not, kept
  as written (`Catalogue::COLOR_PATTERN`) ; any other form is refused (`InvalidArgumentException`, `422` through a
  route), and `null` erases it. No color by default.
  - **A catalogue** — `color` belongs to its display (`MediaCatalogues::DISPLAY`) : a route changes it with the right of
    the display, on a protected catalogue too, and `writes.patch` names it, erasable. `Catalogue` takes it as its last
    argument, and a block of the configuration may declare it.
  - **A storage** — `color` changes with its labels (`MediaStorages::UPDATE_FIELDS`), on a protected storage too.
  - **The console** — `--color` on `create` and `change` of `medias:catalogues` and `medias:storages` ; empty, it
    erases the color. `export` and `import` carry it.

- **The trash of a catalogue and of a storage, counted apart** (2026-12-19) — `trashCount` and `trashBytes` on the
  catalogues of `GET /medias/catalogues` and the storages of `GET /medias/storages` (`oihana/php-schema` ≥ `74f62e05`) :
  the media in the trash, and the bytes of their files — what purging the trash would free. `MediaCatalogues::usage()`
  and `MediaStorages::usage()` give them in the same reading, by sums on `trashed` (`TRASH`, `TRASH_BYTES`).
  - **`medias:catalogues list`** and **`medias:storages list`** — the column `Records` becomes `Media` and `Trash`,
    the latter with the bytes of the trash when it holds media (`mediaTrashLabel()`).

- **`MediaStorageMover`** (2026-12-19) — moves the files of the records of a storage to another one : each file copied
  in the target — unless it holds it already —, its hash read again, then the records changed, then the file of the
  source erased when no record holds it there any more. A record changes its `storage` and nothing else : its key, its
  links, its publication, its address and its `modified` stay (`Arango::TOUCH => false`, `oihana/php-arango` ≥
  `680cca6`). The trash moves too. A file shared with a record that does not move is copied and stays in the source.
  The copies of an image are not moved : they are made again in the cache of the target when asked for, and those of
  the source go at the next prune of the copies.
  - **`plan()`** tells what a move would do, and writes nothing — **`MediaStorageMove`** : the records chosen, their
    files and bytes, those already in the target, those shared, those the source lacks, the bytes to copy, the room of
    the target, and the catalogues chosen that still send their new files to the source.
  - **`move()`** is refused before any copy when the files do not fit in the target, its `minFreeBytes` kept —
    `MediaStorageRefusedException`, `MediaStorageRefusal::NO_ROOM`. The room is checked again before each copy : the
    move stops at the first file that no longer fits. Stopped anywhere, it is taken up again by running it again : a
    record moved no longer names the source, a file copied is not copied again ; one stopped between the records and
    the erasing leaves a file no record holds, which the prune of the files erases. A copy that does not give its
    hash, a file the source lacks, is a failure : its records stay.
  - **`medias:storages move <key> --to <key> [--catalogue <key>]… [--keep] [--yes]`** — without `--yes`, tells what
    would move and whether it fits ; with it, moves the files, one move at a time on an instance (the lock
    `medias:storages:move`, scoped by `MediasStoragesCommand::LOCK_SCOPE`), with a progress bar, and leaves one trace
    in the audit, `medias.storages.move` — the plan as its object, the report as its result. `--keep` leaves the files
    in the source too. The command takes its move in `MediasStoragesCommand::MOVER` ; without it, `move` is refused.

- **The media a catalogue no longer takes** — a type removed from the rules of a catalogue leaves its media there,
  read and linked as before, but not admitted : `Catalogue::admits()` tells whether its rules take a type
  (`matchesMimeType()`, aliases and SVG included). `mediaUnadmittedFormats()` finds, in one reading, the types each
  catalogue holds and no longer takes, out of the trash or with it ; `mediaAdmissionCondition()` keeps their media in a
  query, or the others (`[doc.catalogue, doc.encodingFormat] IN @…`).
  - **`GET /medias?admitted=false`**, and `/medias/count` — the media their catalogue no longer takes ; `true`, those
    it takes ; any other value answers `400` (`MediasController::ADMITTED`).
  - **`unadmittedCount`** in a catalogue (`GET /medias/catalogues`, `/{id}`, the answer of a `PATCH`) — how many, out of
    the trash ; `MediaCatalogues::unadmitted()` counts them, and `medias:catalogues list` shows them (`Unadmitted`).
  - **Not published for the first time** — `PATCH /medias/{id}` `published: true` on such a media answers `409`,
    `reason` = `notAdmitted` ; one already published stays so.
  - **Not linked again** — `MediaAttacher` refuses it (`notAdmitted`, `422` on the routes) before the rules of the
    property, when it receives the register of the catalogues (its new last argument, `catalogues`) ; its links stay.
- **`MediaMover`** — moves a media to another catalogue : the same record, the same key, the same file, which stays on
  its storage. `check()` writes nothing and refuses as a sending would, with the reason of a sending : the media out of
  the trash (`unknownMedia`), the target declared and open, never the catalogue it is in (`sameCatalogue`), its types,
  its sizes, its pixels, its duplicates (`allow` lets it, `refuse` and `reuse` refuse it with the record that holds the
  file), its room ; a folder that is not one of the target refused as at the sending ; a link whose property does not
  take the target refused (`notAdmitted`) with the links. `move()` writes once : the catalogue, the folder — the root by
  default —, the data of the photo the target drops (`caption` and `keywords` are never dropped), and the publication
  when the target is not public. `keys()` lists the media of a catalogue out of the trash, of the types given.
- **`POST /medias/{id}/move`** (`MediasController::move()`, the option `MOVER`) — `{ "catalogue" : …, "isPartOf" : … }` :
  the caller manages the catalogue of the media and sends into the target, else `403` ; a refusal answers the status
  of a sending, `notAdmitted` `409` with `usages`, `sameCatalogue` `422`, `duplicate` with `media` ; a folder of
  another catalogue `422`. `200` and the record moved.
- **`medias:catalogues move <from> --to <key> [--types …] [--folder <key>] [--yes]`** — tells how many media would
  move and which would be refused, and why ; `--yes` moves them one by one, each traced in the audit ; a media refused
  stays where it is. The command takes the move (`MOVER`).
- **`MediaRejection::SAME_CATALOGUE`** (`sameCatalogue`) — a media moved to the catalogue it is in.
- **`MediaRejectedException::$details`** — what a refusal gives besides its reason : the links that refuse a move, the
  record that holds the file.
- **`mediaPurgeDateOf()`** — the day a media of the trash will be purged : the one written, or for a media thrown
  away before it was, the day reckoned from its catalogue.
- **`MediaDiagnosis::$undated`** — the records of the trash whose day of purge was never written, counted by
  `medias:doctor` ; never a disagreement.
- **`MediaPurger::BIND_NOW`** — the bind variable of the day against which the day written is compared.
- **`MediaCataloguesController::ARCHIVE`, `::RESTORE`** — the methods the routes that archive and restore a catalogue
  call, named for their definitions.
- **`medias:catalogues init`** — makes the catalogues of the instance the base does not hold yet, given by the
  definition of the command (`MediasCataloguesCommand::DEFAULT_CATALOGUES` : each with its key, its fields, its
  flags) : all read and checked before one is written, then each given its rights. A catalogue already there is never
  touched ; a second pass writes nothing and says so.
- **`POST /medias/catalogues`** (`MediaCataloguesController::post()`) — makes a catalogue, then its four capabilities,
  given to the role of the rights and to the policies of `policies` : `_key`, the display, the rules and the storage in
  the body, never the flags. The role and every policy are found before anything is written. `201` and the catalogue ;
  `409` a key taken ; `422` a field that cannot be read, a catalogue that cannot be used, a policy missing. The
  controller takes the rights (`MediaCataloguesController::RIGHTS`) ; without them, nothing is made.
- **`POST /medias/catalogues/{id}/archive`** and **`…/restore`** (`archive()`, `restore()`) — close a catalogue to new
  media and open it again, the right of the routes only ; a system catalogue `403` (`reason` : `system`) ; a catalogue
  in the state asked already is left as it is. `can.archive` (`MediaCatalogueCan::ARCHIVE`) : the route, on a catalogue
  that is not a system catalogue.
- **`issues`** on a property of media read (`MediaPropertiesController`, `MediaPropertyField::ISSUES`,
  `MediaProperties::issues()`) — listed, read alone or written, worked out from its catalogues : `archivedCatalogues`,
  `unknownCatalogue` ; an empty list when nothing goes wrong.
- **`medias:catalogues trash <key>`** — tells how many media would go to the trash ; `--yes`, the key typed again in a
  terminal, sends them (`trashedBy` : who runs it), then archives the catalogue.
- **`medias:catalogues destroy <key> [--now [--backup <file>]]`** — tells what would go ; `--yes`, the key typed again,
  destroys a catalogue that holds no media, with its folders and its capabilities. `--now` writes the catalogue and its
  media in `--backup`, or in `medias-catalogue-<key>-<date>.json` in the directory of the option `BACKUPS` — neither :
  refused —, then purges them, then destroys it. The command takes the destroyer (`DESTROYER`).
- **`medias:catalogues change --narrow-properties`** — narrows the properties of media the change would break rather
  than refuse it : each told, each traced (`medias.catalogues.properties.narrow`).
- **`MediaCatalogueRights::check()`** — finds the role and every policy before a catalogue is written.
- **`MediaCatalogueDestroyer`** — the way a catalogue goes, never through a route : `trash()` sends every record of
  the catalogue out of the trash into it (`trashedBy` : who runs it), then archives the catalogue — a dry run tells
  how many first ; `destroy()` removes a catalogue that holds no record, the trash included : its folders, its four
  capabilities, its document ; `destroyNow()` writes the catalogue and all its records in a JSON file, purges every
  record (`MediaPurger::purge()` : links, then the file no other record holds), then destroys it — nothing is purged
  when the file cannot be written. A system or a protected catalogue is neither emptied nor destroyed, a catalogue a
  property of media names is not destroyed (`MediaCatalogueRefusal::SYSTEM`, `PROTECTED`, `NOT_EMPTY`, `PROPERTIES`).
- **`MediaCatalogueRights::revoke()`** — removes the four capabilities of a catalogue : the edges that give them to a
  role or a policy first, then the permissions.
- **`MediaCatalogueProperties`** — the properties of media follow their catalogues : `broken()` returns those a change
  of the rules would break (they held before, no longer after ; one already broken is not the doing of the change),
  `narrow()` narrows them, all checked before one is written, `naming()` those that name a catalogue.
- **`MediaProperty::narrowed()`** — the property narrowed to what its catalogues take : a type no longer taken left
  out, its largest file brought down to theirs, a smallest image left out without a catalogue of images ; null when no
  type would be left — an empty list would take every type, wider, not narrower.
- **`mediaPropertyIssues()`** and **`MediaPropertyIssue`** — what goes wrong with a property, worked out from the
  catalogues it names : `archivedCatalogues` (all archived : no file can be sent through it), `unknownCatalogue` (one
  not declared, or unreadable). Nothing is stored, nothing turns the property off.
- **`MediaCataloguesController`** — the catalogues of the media library as an interface reads them, from the base :
  `list()` (`GET /medias/catalogues` : the active catalogues the caller reads, by `order` then key ; the archived ones
  with `?active=false`), `get()` (one catalogue, archived or not), `patch()` (its display with `manage.<key>` ; its
  rules with `FIELDS:rules.update`, its storage with `FIELDS:storage.update`, neither on a protected catalogue —
  `403` ; a field it does not take, or a rule the catalogue cannot keep, `422`). A catalogue the caller does not read
  (`catalogue.<key>`, checked on the object of the media controller) is never named : `404`. A catalogue is served
  with `alternateName` by language, `photoData` with every data for a catalogue of images, `mediaCount` and
  `usedBytes`, `writes` (what a `PATCH` takes, its display only on a protected catalogue) and `can`
  (`MediaCatalogueCan` : `upload`, `manage`, `publish`, `update`, `rules`, `storage`).
- **`MediasCataloguesCommand`** (`medias:catalogues`) — the catalogues managed from the server : `list`, `create`
  (the catalogue, then its four capabilities through `MediaCatalogueRights`, given to the superadmin and to each
  `--policy`), `change` (an empty value empties a field that may be), `grant` (writes the missing rights again),
  `protect`, `system`, `archive`, `restore`, `export`, `import` (a JSON list, or the `[[medias.catalogues]]` blocks of
  a TOML seed ; a dry run without `--yes`). A label is a text or `<language>=<text>` once a language, a size
  `<name>:<width>[x<height>][:<fit>]`. Every writing leaves its trace in the audit (`medias.catalogues.<action>`).
- **`MediaCapability::STORAGE_UPDATE`** (`storage.update`) — the capability that changes the storage of a catalogue.
- **`MediaRejection::ARCHIVED_CATALOGUE`** (`archivedCatalogue`) — a file sent to an archived catalogue : `422` for
  a caller who reads the catalogue ; `403` is unchanged for one who does not.
- **`MediaCatalogues`** — the catalogues of the media library as documents of the base, as `MediaStorages` is for the
  storages : `create` (its name is its key when it gives none ; active, neither protected nor a system catalogue),
  `change` (the command : every field but the key and the flags), `update` (a route : its display — `name`,
  `alternateName`, `description`, `order` —, even on a protected catalogue ; its rules — `RULES` — with the right of
  the rules, its `storage` with the right of the storage, neither on a protected catalogue), `archive` (refused on a
  system catalogue), `restore`, `protect`, `system`, `find`, `all` (the export), `import` (every catalogue read and
  checked before one is written ; `MediaCatalogueChange`), `usage` (the records and their bytes by catalogue, the
  trash included). Every writing builds the whole catalogue first (`Catalogue::fromArray()`) and writes it whole, its
  defaults included ; the storage it names must be declared and active. A refusal is a
  `MediaCatalogueRefusedException` (`MediaCatalogueRefusal` : `rules`, `storage`, `protected`, `system`) ; a field that
  cannot be read, or that it does not take, an `InvalidArgumentException`.
- **`MediaCatalogueRights`** — the rights a catalogue is born with : its four capabilities (`catalogue.`, `upload.`,
  `manage.`, `publish.` + its key) written as permissions, the same as a seed writes them (`object` and the first word
  of the `subject` given by the application ; a description in English and in French from the label of the
  catalogue), and given to a role — the superadmin by default — and to the policies named, through their edges. A
  permission or an edge already there is kept : granting twice changes nothing. The role and the policies are found
  before anything is written.

- **`MediaRoomAlerter`** — tells the team by email when the media library runs short of room : in French, in plain
  text, the origin first (`alertOrigin()`), one email a problem, for a storage, the copies of a storage or a
  catalogue. Three cases (`MediaRoomCase`) : **refused** — a file or a copy refused for want of room (`507`) emails at
  once, then not again for the same thing during `REFUSAL_DELAY` (an hour) ; **alert** — the diagnosis finds a storage
  under its `alertFreeBytes`, or a catalogue at `MediaDoctor::ALERT_RATIO` of its room : an email each run while it
  lasts, with the trend since the last measure (`−4 GB depuis le …`, `sans changement`) and since when it lasts ;
  **normal** — what had alerted or refused is back above its threshold : one email. The recipients are the `emails` it
  is given (`[medias.alerts]`), else those of the alerts of the scheduled jobs ; `enabled`, the environment and the
  machine are those of the alerts. It never throws : an email that cannot leave, or a journal that cannot be written,
  goes to the log, and the `507` is answered all the same.
- **`MediaHistory`** — the journal of the media library, a collection of its own : one line added at a time, never
  changed, kept `keepDays` (two years by default, `[medias] historyDays`) through `purgeAt` and an index TTL. A line is
  a `CheckAction` : `room` for a measure of a storage, of its copies or of a catalogue, `roomAlert` for an email about
  the room, its case in `result.case` (`MediaHistoryType`, `MediaRoomField`, `MediaRoomSubject`). `lastMeasure()` and
  `lastAlert()` read the last line of a kind — the model sorts on `startTime` (`MediaHistory::SORTABLE`).
- **`MediaDoctor::tellRoom()`** — gives the room a diagnosis found to its alerter, which writes each measure in the
  journal and sends the emails it calls for ; `null` without an alerter.
- **`MediaConfig::ALERTS`**, **`MediaConfig::HISTORY_DAYS`** — `[medias.alerts]` (its `emails`) and `[medias]
  historyDays`.
- **`MediasStoragesCommand init`** — makes the storage of an instance when the base does not hold it yet, and changes
  nothing when it is there : its fields come from the option `MediasStoragesCommand::DEFAULT_STORAGE` the instance
  gives (`_key`, `driver`, `root`, `cache`…), its directories are made as `create` makes them, its trace is
  `medias.storages.init`. Run once on an instance that has no storage yet. A storage `init` or `create` makes without
  a room now takes the room of the instance — the options `MediasStoragesCommand::MIN_FREE_BYTES` and
  `ALERT_FREE_BYTES`, the `minFreeBytes` and `alertFreeBytes` of `[medias]` — unless `--min-free` / `--alert-free`
  say otherwise ; an empty option leaves it without one.
- **`MediaStoragesController`** — the storages of the media library as an interface reads them : `GET
  /medias/storages` lists the active ones (`?active=false`, the archived ones), `GET /medias/storages/{id}` reads one
  (`404`), `PATCH /medias/storages/{id}` changes its labels, and its room with the capability `FIELDS:rules.update`
  (`MediaCapability::RULES_UPDATE`) on a storage that is not protected (`403` ; `422` for anything else, its
  directories, its driver, its flags). A storage is served as a `MediaStorage` : its labels — an `alternateName`
  missing is its name in the language of the API —, its driver, its room and its flags ; its room as measured
  (`freeBytes`, `totalBytes`), what its records keep (`mediaCount`, `usedBytes`), the catalogues that keep their files
  in it ; `writes`, what a `PATCH` takes — the same for everyone, without the room on a protected storage —, and
  `can`, what the caller may do (`MediaStorageCan` : `update`, `rules`). Its directories and the name of its
  credentials (`root`, `cache`, `secret`) never leave the server. No route makes nor destroys a storage.
- **`MediasStoragesCommand`** — the storages of the media library managed from the server : `list` (each storage, its
  state and its flags, its records and their bytes, its room and its directories), `create <key> --driver --root
  [--cache] [--name] [--min-free] [--alert-free] …`, `change <key> …` (an empty value empties a field that may be),
  `protect` and `system <key> <true|false>`, `archive` and `restore <key>`, `destroy <key> [--remove-dirs]` — its key
  typed again, or `--yes` ; never a directory another storage uses —, `export [file]` and `import <file> [--yes]
  [--root <key>=<dir>]`, which reads a JSON export or the `[medias]` section of a TOML file — the seed ; a file that
  cannot be read ends on a failure, nothing written. A directory the command makes is given the mode and the owner of
  `[medias] chmod` and `chown` (`MediaConfig::CHMOD`, `CHOWN`) — a warning when they cannot be given, the directory
  kept. Every change leaves its trace in the audit : who ran it on the server, the storage before and after
  (`AuditResource::MEDIAS`, method `CLI`).
- `MediaStorages::usage()` : what the records keep in each storage, their count and their bytes, in one reading. The
  model of the records it takes is now a `CountModel&ListModel`.
- `MediaConfig::SECTION` : the name of the section of the media library, `medias`.
- **The storages of the media library as documents of the base** — a storage is managed while the API runs, no more
  only in the configuration. `Storages::fromDocuments()` builds the register from the documents of the storages
  (`_key`, `driver`, `root`, `cache`, `minFreeBytes`, `alertFreeBytes`, `active`) : a document that cannot be read —
  no key, a driver it does not know, a directory that is missing, a room that is not bytes, a key declared twice — is
  set apart and named (`unreadable()`, `isUnreadable()`), the other storages stay usable. An archived storage
  (`active` false) is still read : its files stay served, no catalogue may name it (`isActive()`).
- Each storage keeps its own room : `Storages::minFreeBytes()`, the room under which it refuses a file, and
  `alertFreeBytes()`, the room under which the doctor alerts. In the configuration, the `minFreeBytes` and
  `alertFreeBytes` of the section are the room of a storage that gives none, and a block of `storages` may give its
  own. The doctor alerts on a storage that cannot be read too.
- `MediaStorages` writes the storages : `create()` (its name is its key when it gives none), `change()` — every field
  but its key and its flags, for the command —, `update()` — what a route changes : its labels, and its room with the
  right of the rules only, never on a protected storage —, `archive()` and `restore()`, `protect()`, `system()`,
  `destroy()` — the document only, its directories and files left as they are —, `find()`, `all()` (the export : a
  directory under the project is written `{{{projectPath}}}`) and `import()` (every storage read and checked before
  one is written ; `roots` puts another root to a storage, `MediaStorageChange` : `created`, `updated`, `unchanged`).
  Every writing checks the storage : its key, a driver it knows, directories that exist and can be written, a room in
  bytes, an alert never under the room kept free. A storage a catalogue names is neither archived nor destroyed, nor
  one that keeps the files of a record, nor a system storage : `MediaStorageRefusedException` and its reason,
  `MediaStorageRefusal` (`holdsMedia`, `inUse`, `protected`, `rules`, `system`). `MediaStorages::HIDDEN` names the
  fields no route gives : `root`, `cache`, `secret`.
- `mediaIsLabel()` : whether a value is a label of the media library — a text, or a text by language. `MediaProperties`
  reads its labels with it.
- The original of a media whose storage cannot be read answers `503` (`MediasController`), without telling why : the
  reason stays in the diagnosis.
- **The properties of the types of resource that hold media** — the first half of the attachment of a media to a
  resource. A type of resource that receives media is declared in the code of the application : `MediaResource`
  (`collection`, `model` — the service of its model —, `path`) in the register `MediaResources`. Its properties —
  `product.image`, `product.photos`, `product.notice` — live in the data, made by the administrator of the media
  library, no deployment needed : `MediaProperty` (`resource`, `name`, `max` — 1, one media ; more, an ordered list —,
  `catalogues`, and limits of its own : `mimeTypes`, `maxBytes`, `minWidth`, `minHeight`, `photoData`, `active`). A
  property only narrows its catalogues, never widens them (`MediaProperty::check()`) : its type is declared, its
  catalogues too, each of its types of file is taken by one of them, its largest file is no larger than theirs, a
  smallest image asks for a catalogue that takes images. Its key is its type and its name, `products.photos` ; both
  never change.
- `MediaProperties` makes (`create()`), changes (`change()` — a limit set to null is removed), reads (`find()`, `get()`,
  `all()`) and imports (`import()`) the properties, each writing checked again ; an import is read and checked whole
  before one property is written, and leaves the properties it does not name as they are (`MediaPropertyChange` :
  `created`, `updated`, `unchanged`). A label (`alternateName`, `description`) is a text, or a text by language.
- `MediaPropertiesController` : `POST /medias/properties` (`422` when the property cannot be read or asks more than
  its catalogues, `409` when its type already has a property of that name), `PATCH` and `DELETE
  /medias/properties/{id}` (`404`) ; the list and the reading are those of a documents controller. Its fields :
  `mediaPropertyFields()`.
- `MediasPropertiesCommand` : `export [file]` writes every property in a JSON file — or prints it —, `import <file>`
  tells what each would become, `--yes` writes them.
- **The links between the media and the resources** — the second half : a media is put in a property of a resource by
  an edge from the resource to the media (`MediaLinkField` : `property`, `position` — from 0, without a gap —, `origin`,
  with `additionalType`, the type, and `author`). `MediaAttacher` links a media (`attach()` : the property is one of
  the type and takes new media, the media is out of the trash and taken by the property — `MediaProperty::refusal()` —,
  not there already, the property not full), replaces the media of a property of one media (`replace()`), moves a
  link (`move()`), removes it (`detach()` — the media stays in the media library), reads the links of a resource
  (`links()`), those of a media (`usages()`) and counts those of a property (`count()`). Every link names who set it :
  `MediaOrigin::MANUAL` through the routes, or the name of a source — a connector —, whose links only it changes ;
  `sync()` sets the links a source holds on a resource and leaves those set by hand. The reasons of a refusal join
  `MediaRejection` : `alreadyAttached`, `inactiveProperty`, `managedBySource`, `notAdmitted`, `propertyFull`,
  `unknownMedia`, `unknownProperty`.
- `MediaAttachmentsController`, one service for each type of resource : `GET /{type}/{id}/medias` and
  `/{type}/{id}/medias/{property}` read the links and their media as `/medias` reads them — a media the caller cannot
  read is left out, a media in the trash is shown, reduced to `_key`, `name`, `trashed` and `purgeDate`, to whoever
  manages its catalogue —, `POST /{type}/{id}/medias/{property}` links a media (`{ media , position }`, `201`), `PUT`
  replaces the media of a property of one media, `PATCH` and `DELETE /{type}/{id}/medias/{property}/{link}` move and
  remove a link. A resource that is not there, or a media the caller cannot read, answers `404` ; a refusal, the status
  of `MediaAttachmentsController::REJECTION_STATUS` and its reason under `reason`.
- `GET /medias/{id}/usages` (`MediasController::usages()`, option `ATTACHER`) : where a media is used. The links of a
  media of the trash are read by whoever manages its catalogue.
- A purge removes the links of the media first, when `MediaPurger` is given the links (`attacher`, its last argument) ;
  `MediaPropertiesController` keeps a property through which a resource holds a media (`409`, option `ATTACHER`).
- **A file sent through a property** : `POST /{type}/{id}/medias/{property}` with a file (`file`, and the fields of
  `POST /medias`) puts it in the media library, then links it — one call. The file enters one of the catalogues of the
  property (`catalogue` of the form, or the one catalogue of the property ; `422` otherwise), with the right to send
  into it (`403`) ; a file the property then refuses leaves the media library again, unless it was already there
  (`MediaAttachmentsController`, options `RECORDER`, `FOLDERS`, `PURGER`).
- The `photoData` of a property takes part only when a file enters the media library through it : between the rule
  of the catalogue and the choice of the sending, the stricter rule wins (`drop` before `ask` before `keep`) — a
  property narrows, never widens. `mediaKeptPhotoData()` gains its third argument, the rules of the property ;
  `MediaRecorder::record()` its argument `photoRules`.
- **The broken links** — whose resource, or whose media, is gone — : `MediaAttacher::broken()` reads them,
  `detachBroken()` removes them and moves up the links after them (`mediaBrokenLinkCondition()`). `MediaDoctor`, given
  the links (`attacher`), counts them in its diagnosis (`MediaDiagnosis::$links`) — never a disagreement, never an
  alert — and removes them (`pruneLinks()`) ; given the copier (`copier`), it removes the copies no original asks for
  (`pruneCopies()`).
- `command:medias:doctor` prints the broken links ; `--prune` touches the files, the copies and the links
  (`MediaPruneTarget`) — `--only` and `--except` name some of them, separated by commas ; `--type` keeps the links of
  one type of resource.

- **The copies of an image.** A catalogue names the sizes of its copies — `sizes`, a list of `MediaSize` (`name`,
  `width`, `height`, `fit` : `contain` by default, or `cover`, cut around the center) — and `MediaCopier` makes them from
  the original (`fitImage()` of `oihana/php-files`, `28771b0` or later) : turned upright, fitted into the box, never
  larger, written without the data the photo tells of itself but its color profile. A catalogue also says `formats`
  (`webp` by default ; `jpeg`, `png`), `quality` (80) and `copies` — `demand` (the default : made when a reader first
  asks), `upload` (made by the run of the copies, or by the first reader before it), `none` (`MediaCopies`). A copy is
  kept in the storage of the copies of the storage of its original — `cache`, the root of a `[[medias.storages]]`
  block, read by `Storages::cache()` —, by the SHA-256 hash of what made it : its original, its size, its format, its
  quality ; a setting that changes gives other keys. Its room is guarded by `minFreeBytes`, and never counts in
  `maxTotalBytes`. A catalogue with copies on a storage without `cache` is refused when the copier is built.
- `GET /medias/{id}/content?size=<name>` returns a copy (`MediaQuery::SIZE`) : in the first format of the catalogue the
  reader accepts (`Accept`, `negotiate()` of `oihana/php-http`), else PNG for an image with transparency
  (`imageHasAlpha()`), JPEG for another ; made in the request when it is missing ; its key as `ETag`, with
  `Vary: Accept` and a `Content-Disposition` named after the record with the extension of the copy. A size the catalogue
  does not declare, or a media without copies — a catalogue `none` or without sizes, an SVG, a PDF — answers `422`,
  `reason` = `unknownSize` (`MediaRejection::UNKNOWN_SIZE`). The original of a media that has copies — an image of
  pixels of a catalogue that makes copies — asks in addition for `FIELDS:content.original`
  (`MediaCapability::CONTENT_ORIGINAL`), else `403` ; the original of a media without copies is read as before.
- Every record of a hosted image whose catalogue makes copies lists them under `thumbnail` (`mediaThumbnail()`) :
  `name`, `width`, `height` — computed from those of the original, nothing read on the disk — and `contentUrl` ; no
  format, which the reader chooses.
- `MediasCopiesCommand` makes the missing copies of the catalogues `upload`, or of one catalogue whatever its moment
  (`--catalogue`) — a copy that cannot be made is reported, the others go on, and the command ends on a failure — ;
  `--prune` lists the copies no record and no setting expects any more (a media purged, a size, a format or a quality
  changed ; a record in the trash keeps its copies), `--prune --yes` removes them (`MediaCopier::prune()`).
- `MediaDoctor` measures the copies of each storage (`MediaDiagnosis::$copies`), and `MediasDoctorCommand` prints them
  under their storage — measured, never checked : a copy is made again whenever it is missing.
- `mediaHasPixels()` tells an image made of pixels — `image/…` but SVG — : the way in measures it, the copier copies it,
  and `Catalogue::takesImages()` rests on it.

- **A photo tells of itself.** The way in (`MediaRecorder`) reads, in an image it takes, what the file tells
  (`readImageData()` of `oihana/php-files`, `d9d591e` or later) : the position, the date of the shot, the camera, the
  author and the copyright, the caption and the keywords. It keeps them as the catalogue says — `photoData`, a rule by
  data (`MediaPhotoData`) : `keep`, `ask` (kept only when the sending asks) or `drop` (`MediaPhotoRule`) ; a catalogue
  that says nothing keeps every data but the position, so that no position is kept without wanting it — and as the
  sending says : `photoData[<data>]` = `keep` or `drop` in the form of `POST /medias`, or the argument `photoData` of
  `record()`, which never keeps more than the catalogue allows (`mediaKeptPhotoData()`). The record gets
  `contentLocation` (`{ geo : { latitude, longitude, elevation } }`, a `Place`) and `exifData` (a list of
  `{ name, value }` : `make`, `model`, `author`, `copyright` — never the whole EXIF), which the way in alone writes ;
  `dateCreated`, `caption` and `keywords` are filled when the caller gives none (`mediaPhotoFields()`). A data the file
  does not give, or cannot be read, is left out — never a refusal. The file stored keeps them all, as it came.
- **The position is read only with its capability** : `MediasController` takes `contentLocation` out of every record a
  caller reads — a list, a media, the record a sending or a change returns — unless the caller holds
  `FIELDS:location.read` (`MediaCapability::LOCATION_READ`) ; never without an authenticated user. A choice of the form
  it cannot read answers `422`.
- `mediaFields()` reads `contentLocation` and `exifData`, and says what `width` and `height` already were : those of
  the image turned upright, as it is seen.

- **The media library watches its room.** `MediaDoctor` measures each storage that measures itself
  (`StorageInventory` of `oihana/php-files`, `7388791` or later) and each catalogue — its records and their bytes, the
  part in the trash, the room it has —, and checks every hosted record against its file : a record without its file
  (or whose storage is no longer declared), a file that does not weigh what its record says, and, with `verify`, a file
  that no longer gives its hash. A file several records hold is checked once. The files no record holds are listed,
  never an alert ; `prune()` removes those older than `pruneAfterDays` (7 by default) and still held by no record — the
  age guards a file whose record is being written. It reads every record with `stream()`, one at a time, and the room of
  the catalogues with one `COLLECT`. Its findings are a `MediaDiagnosis` of `CatalogueRoom`, `StorageRoom`,
  `FileIssue` and `OrphanFile` (`oihana\api\medias\diagnosis`) ; `alerts()` says what goes wrong in sentences : a
  storage under `alertFreeBytes`, a record without its file, a changed file, a catalogue at 90 % of its room or more.
- `MediasDoctorCommand` runs it : the room of the storages and the catalogues, every size written by `formatFileSize()`,
  the lists of what disagrees (twenty lines each) ; `--verify` reads every file again, `--prune` lists what may go and
  `--prune --yes` removes it. It ends on a failure when `alerts()` says something, so that the task that runs it sends
  its alert ; a file no record holds is no failure.
- **A catalogue may have a room** : `maxTotalBytes`, the bytes all its files may take, its trash included (a media
  thrown away keeps its file until the purge) ; no limit when absent, and never less than its `maxBytes`. The way in
  (`MediaRecorder`) refuses a file that would pass it : `catalogueFull`. A file the rule `reuse` takes back costs
  nothing.
- **The way in keeps room on the storage** : `MediaRecorder` takes `minFreeBytes`, and refuses a file that would leave
  its storage less room than that : `storageFull`. A file the storage already holds takes no more room on it ; a
  storage that cannot tell its room is not guarded.
- `MediasController` answers both refusals `507 Insufficient Storage`.
- `MediaConfig` names the keys `alertFreeBytes`, `minFreeBytes`, `pruneAfterDays` (the `[medias]` section) and
  `maxTotalBytes` (a catalogue).
- **A resource shows its media in its own record** — one field by property, without a second call : `cover` one
  media, `photos` an ordered list. `mediaPropertyRelation( $edges , $property , $path )` returns the relation to put
  under the `AQL::EDGES` of the model of the resource, under the name of the property : it walks the links of the
  resource, keeps those of the property — on the link, `AQL::EDGE_WHERE` (`oihana/php-arango`) —, keeps the media of
  the catalogues the caller reads and out of the trash (`MediaRelation::BIND`), and sorts them by their place then by
  their link. A media it does not keep is absent, without an error : a property of one media is then `null`. Its
  fields, `mediaRelationFields()`, are what a reader needs to show a media — its key, name, caption, catalogue, nature,
  format, dimensions and address — and its `position`, read on the link ; the rest is read at `/medias/{key}`.
- `mediaPropertyField( $fields , $name , $list )` adds the field of a property to the fields of the model —
  `Filter::EDGE` or `Filter::EDGES` —, with what an ordinary field declares besides (`Field::SKINS`,
  `Field::REQUIRES`…). It never takes the place of a field the model declares : with `override: true` only, the media
  then show in the record and the stored field stays in the base, untouched.
- `MediaRelationTrait`, for the controller of the resource : `bindMediaRelations()` binds the catalogues the caller
  reads before a query, `presentMediaRelations()` gives the media of the records their copies (`thumbnail`) after it —
  objects or arrays, as the relation gives them ; a field the record does not carry is left out.
  The capabilities of the catalogues are those of the media library, read on its object (`MediaRelation::OBJECT`),
  whatever the object of the controller. Its options : `MediaRelation::CATALOGUES`, `FIELDS`, `OBJECT`.
- `mediaThumbnails()` : the copies of media records, out of `MediaPresentationTrait::thumbnails()`, which calls it. It
  takes the records by reference : a record is an object or an array with keys — a relation of a model gives its
  media as arrays, measured on a live base —, a list an array without keys.
- **A property keeps its shape.** The code of a type shows a property as one media or as a list ; `MediaProperties`
  refuses that its `max` makes it the other — from 1 to more, or from more to 1 — in `change()` (`PATCH
  /medias/properties/{id}` : `422`) and in `import()`, read whole before one property is written. To change of shape,
  make another property.
- **The catalogues a caller reads** : `MediasController::listCatalogues()` (`MediasController::LIST_CATALOGUES`, for a
  route `GET /medias/catalogues`) lists them in the order of the configuration, each with the rules a screen needs —
  `key`, `name`, `mimeTypes`, `maxBytes`, `maxPixels`, `duplicates`, `trashDays`, `photoData` (a catalogue of images,
  every data with its rule), `sizes`, `public` —, what the caller may do in it (`can` : `upload`, `manage`) and how many
  media it holds out of the trash (`total`), counted in one query under the rule of reading. What belongs to the
  installation stays out : `storage`, `maxTotalBytes`, `copies`, `formats`, `quality`. A caller who reads no catalogue
  gets an empty list, without a query. `mediaCatalogueFields()`, `MediaCatalogueField`, `Catalogues::values()`.
- **A copy is kept by its reader for good, while it does not change.** The address of a copy carries its version,
  `v` (`MediaQuery::VERSION`) : `mediaCopyVersion()`, a short fingerprint (`MediaSize::VERSION_LENGTH`, 16 hexadecimal
  characters) of the original, the size, the quality and the formats of the catalogue — the format the reader gets is
  chosen by its `Accept`, already named in `Vary`. With the right version, the copy is sent with `Cache-Control:
  private, max-age=31536000, immutable` (`MediasController::COPY_MAX_AGE`) ; without it, or with another, the copy is
  sent as before, `private, no-cache` — never refused. `mediaThumbnail()` takes the hash of the original to add the
  version ; `mediaThumbnails()` reads it in the record, and `mediaRelationFields()` reads it too, for the media of a
  relation. The original stays `no-cache`.
- **Where a media is used names its resource** : each link of `GET /medias/{id}/usages` carries `resource` —
  `type`, `id`, `name` (`MediaUsageField`). The name is read by the model of the type, with the field the type names
  (`MediaResource::$name`, `name` unless told), and only for a caller who may read the resource — the route `GET
  {path}/:id` of its type, asked once a type ; null for any other, for a type the controller does not know, and for
  a resource gone. `MediasController::RESOURCES` gives the controller the types of resource.
- **A media is published** : `PATCH /medias/{id}` takes `published`, `true` or `false`, with the capability
  `publish.<catalogue>` (`MediaCapability::PUBLISH`, `mediaPublishCapability()`) — without it `403` —, and to publish,
  a public catalogue — else `422`, `reason` `notPublic` (`MediaRejection::NOT_PUBLIC`). Publishing writes
  `datePublished` and `publishedBy` (`MediaProp::PUBLISHED_BY`) — a media already published keeps them —, unpublishing
  removes them ; neither is written by hand, and the trash does not unpublish. `mediaFields()` reads both,
  `mediaRelationFields()` reads `datePublished`. `GET /medias/catalogues` tells whether the caller may publish in a
  catalogue (`can.publish`, false in a catalogue that is not public).
- **A file read without a token** : `MediasController::file()` (`MediasController::FILE`, for a route `GET
  /files/{id}`, `?size=` for a copy) opens with one of two keys, and answers `404` without a reason to anything else.
  The public key : a media read without a token by its publication (`mediaIsPublic()` — a public catalogue, a
  published media, a file the API keeps, out of the trash), its copies, and its original only when its catalogue makes
  no copies of it ; kept by a browser or a proxy, `public, max-age=` (`MediasController::PUBLIC_MAX_AGE`, an hour by
  default), never `immutable`, so that a media unpublished stops being seen. The signed key : the address carries
  `exp` and `sig`, the signature of its path and its query, any media out of the trash, kept privately until the link
  expires. The answer is that of the content — the same `ETag`, `304`, `Range`, name and format of a copy : the
  sending of an original moves to a private method both share. A record gives the public addresses for every reader
  (`MediasController::PUBLIC_URL`, `MediaRelation::PUBLIC_URL`, the third parameter of `mediaThumbnails()`) : its
  copies, and its file when it has no copies ; the original of an image with copies keeps its address with a token.
- **The signed links** : `MediasController::link()` (`MediasController::LINK`, for a route `POST /medias/{id}/links`)
  makes an address that opens a file without a token until it expires — `201`, `{ url , expires }`. Its body, optional :
  `size` (else the original, with `FIELDS:content.original` when the media has copies — `403` without) and `expires`
  (a date to come, `422` else ; later than the longest a link lives, `422` `reason` `tooLong` —
  `MediaRejection::TOO_LONG`). `404` for a media the caller cannot read, `422` `unknownSize`, `503` without a secret.
  `MediaLinks` signs and checks them (`sign()`, `verify()`, `expiry()`, `fromConfig()` — the table
  `[medias.links]` : `secret`, `ttl`, an hour by default, `maxTtl`, a week by default) : nothing is stored, changing
  the secret revokes them all. `MediaConfig::LINKS`, `SECRET`, `TTL`, `MAX_TTL`, `MAX_AGE`.

### Changed

- **What the texts people read or accept had alone can serve another domain** (2026-12-30) — the classes of `/legal` held it, and a
  second register would have copied it. Nothing changes for who calls `/legal`, but the sentence of its `403`.
  - `AnswerRefusalTrait` answers the refusals of a route, `ManageTrait` checks who asks for `?manage=true`, `IconWriteTrait` writes
    an icon with the other fields.
  - `BodyInput` checks a body field by field, and `accountJoins()` joins the accounts a document names.
  - `InvalidFieldsException` and `RefusedException` are the parents of `LegalInvalidException` and `LegalRefusedException`.
- **The hash of the access token no longer has to be served to tell the session of the caller** (2026-12-29) —
  `GET /me/sessions` wrote `current` by comparing `tokenHash`, so the model had to give it to the client. The session is now
  recognized by its key, which the authentication gives with the request ; without it, it is looked for by the hash, as
  before. The model of the sessions may leave `tokenHash` out of its `AQL::FIELDS`.
  - `CurrentSessionTrait` holds it, with the filter `current` : `MeSessionsController` and `SessionsController` share it.
- **`auth:indexes` adds an index on the date of the audit logs** (2026-12-29) — `[ created ]`, next to `[ agent, created ]`,
  which only serves the activities of one account. The listing of every account, the most recent first, read and sorted the
  whole collection for each page ; it now reads that page alone. On a database that is already there, run the command again :
  it leaves the other indexes as they are.
- ⚠️ **`UnderMaintenance` and `Retired` receive their settings from their definition** (2026-12-28) — the two middlewares that
  stop the API for everyone read them in the configuration of the application ; `UnderMaintenance` even had a property
  `$maintenance` that nothing read. They now take `( Container $container , array $init = [] )`, as the other middlewares :
  - `UnderMaintenance::ENABLED` and `UnderMaintenance::RETRY_AFTER` ;
  - `Retired::ENABLED`, `Retired::NEXT` and `Retired::VERSION`.

  🚨 **Add a definition for each when updating** : without one, the container builds the middleware with its defaults, and
  `[app] maintenance = true` or `[app] retired = true` no longer stops anything. The property `$maintenance` is gone.
- **The traces of the passwords, and of the deletion of a superadmin, may have an end** (2026-12-28) — the audit removes a trace
  on the date it carries, `purgeAt`. The middleware `AuditLog` writes it, but these traces are written apart, without a date :
  they stayed for ever. The option `purgeAfter`, a number of days, now gives them one.
  - It is an option of `MePasswordController`, `InvitationAcceptPasswordController`, `PasswordResetConfirmController` and
    `AuthSuperadminDeleteCommand`.
  - `AuditRetentionTrait` holds it, and `AuthRolesPermissionsCommand`, which already had the option, uses it too.

  Without the option, or with `0`, a trace is kept for ever, as before. The traces already written are not changed.
- **`GET /me` may be read with a lighter skin** (2026-12-27) — an application asks for it at each page, and it always read the
  account with the skin `full`, so every field of every permission of every role. `MeController` takes two options, the ones of
  the other controllers :
  - `ControllerParam::SKIN_DEFAULT`, the skin the account is read with. The base role, whose permissions become
    `inheritedPermissions`, is read with the same one : the model of the roles must serve its `permissions` in it.
  - `ControllerParam::SKINS`, the skins the request may ask for, as `GET /me?skin=full`. A skin out of the list falls back on
    the one of the definition ; several at once (`?skin[]=…`) are refused, `400`, as on the other routes.

  Without these options nothing changes : the skin is `full`, and the request does not choose.
- **The level of the caller is read without the permissions of their roles** (2026-12-27) — `getCurrentUserMaxLevel()` read the
  caller with the skin `full`, so every permission of every role, to keep one number. It reads them with the skin `default`,
  which holds the roles and their level. The rule does not change : the highest level of the roles, read in the base at each
  request, never the copy `maxLevel`.

  ⚠️ The model of the users must serve `roles`, with their `level`, in the skin `default`. Without them the level is 0, and
  what it protects is refused.
- **The media library stands alone** (2026-12-27) — `medias/` and `commands/medias/` used thirteen things of the rest of the
  package, and could not live without it. They now use nothing of it : what they need of the application comes through three
  interfaces, and the rest is in the library it belongs to. Nothing changes in the routes, the answers, the data or the commands.
  - `medias\interfaces\MediaMailer`, `MediaDeferrer` and `MediaCaller`, new : who sends the mails, who keeps a task for after
    the response, which service calls. `MailerService`, `AfterResponse` and `ServiceCall` implement them, so an application
    wires the same services as before. `ServiceCall::verifiedKey()` is new.
  - `MediaMailVariable` and `MediaAlertConfig`, new, name what the media library gives its mails and reads of its alerts.
  - `mediaClientIp()`, new, reads the address of the caller the application resolved, never a header.
  - A test refuses any name of the rest of the package in these two folders.

  ⚠️ `ClientIp::ATTRIBUTE` is now `clientIp`, the name of `RequestAttribute::CLIENT_IP`, instead of `client_ip`. Code that reads
  the constant or `ClientIp::from()` has nothing to do ; code that wrote the text must follow.
- **`MePropertyController` reads the account with the skin its definition names** (2026-12-27) — it read the whole account, all
  the permissions of its roles included, to answer one property. `ControllerParam::SKIN_DEFAULT` now names a lighter skin when
  one serves the property as well. Without it, the skin stays `full`, and the request still has no say in it.
- **`auth:import` brings the texts of a seed to the permissions already there** (2026-12-26) — a permission that existed was
  left as it was : a text corrected in a seed never reached an instance already installed, which kept showing the former one. The
  description of the seed now replaces the stored one, language by language, and the command tells how many it updated :
  `0 created, 148 already existed, 60 descriptions updated`. A second import writes nothing.
  - The path, the method and the effect of an existing permission are still never touched. A language the seed does not have is
    kept, and an empty text of the seed erases nothing.
  - `auth:generate:permissions --assign` does not do it : a generated text never replaces one written by hand.

  ⚠️ A description changed by hand in the base, on a permission a seed declares, is replaced : write it in the seed.
- **`auth:generate:permissions --assign` gives no second permission to a route** (2026-12-26) — a route is authorised by its path
  and its method, and the subject of a permission is free. A route seeded under a chosen subject was generated again under
  another : the same right twice, with a poorer text. The roles now receive the permission the route already has. A permission
  that denies is never taken for it.
  - `PermissionIndexTrait` reads which permission guards each route. `auth:routes:dump` uses it too.
- **The second argument of `command:medias:properties` is named `key`** (2026-12-26) — it was `file`. Nothing changes in a
  terminal ; code that runs the command by the names of its arguments must follow, and `ARGUMENT_FILE` is now `ARGUMENT_KEY`.
- ⚠️ **`MediaProperties::issues()` takes the whole property** (2026-12-26) — it took the catalogues of a property, and now takes
  its document, for an issue may come from its type of resource : `issues( $property )`, no longer its list of
  catalogues.
- **The media a property already holds is never refused** (2026-12-26) — once the rules of a property became stricter, giving it again
  the media it holds was refused : a form that sends the whole of a resource could no longer be saved without another media.
  `MediaAttacher::replace()`, so `PUT /{type}/{id}/medias/{property}`, now leaves it as it is without checking it. Another media is
  checked as before.
  - `replace()` checks everything before it removes a link.
- **A smallest width or height no longer refuses a SVG** (2026-12-25) — a property with a `minWidth` or a `minHeight` refused
  every SVG, as it does a video. These limits keep a blurred image out, and a SVG is never blurred : `MediaProperty::refusal()`
  now takes it, whatever its dimensions. Its catalogue, its type and its weight are still checked.
- ⚠️ **`additionalType` everywhere in the media library, `type` nowhere** (2026-12-24) — a media named its kind with
  `additionalType`, a share, a link and a line of the journal with `type`. They all say `additionalType` now. The values do
  not change.
  - **Served** : `object` and `recipient` of a share, `object` of a link, each recipient found, each line of the journal,
    `resource` of a usage, and the record a visitor reads (`GET /links/{token}`).
    `"object" : { "type" : "folder" }` becomes `"object" : { "additionalType" : "folder" }`.
  - **Asked** : `?additionalType=` in place of `?type=` on `GET /me/shares`, `GET /medias/shares/recipients` and the
    journals. ⚠️ `?type=` is no longer read, and no error says it : the whole list comes back. A kind of line that does not
    exist answers `422` with the `reason` `additionalType`.
  - **Stored** : a link keeps `additionalType`. ⚠️ An application renames the field `type` of its links, and the index that
    holds it, when it installs this version : a link stored with a `type` opens nothing. The filter and the facet of its
    list of links take the new name too. The shares and the journal are stored as before.
  - `MediaShareField::TYPE`, `MediaShareLinkField::TYPE`, `MediaShareEventField::TYPE` and `MediaUsageField::TYPE` are
    removed : use `Schema::ADDITIONAL_TYPE`. It needs the `MediaShareLink` of `oihana/php-schema` without `type`.
  - Unchanged : `recipientType` in the body that makes a share, and the option `TYPE` of the controllers.
- **The connected account is no longer read whole to find its key** (2026-12-24) — a request carries the identifier of the
  provider of identity, and the API needs the `_key` of the account, or its status. The users model was asked without any
  field : it answered the roles, the permissions and the identities too, which were then dropped. The reads now name their
  fields, with `Arango::QUERY_FIELDS` :
  - `CurrentUserTrait::resolveUserKey()` and `AuditLog` read the `_key` ;
  - `CheckJwtAuthentication` reads the `_key` and the `status`, for the account of a session that is no longer valid and for
    the owner of a service.

  The answers and the refusals do not change.
- **A catalogue that takes no image may name sizes** (2026-12-23) — it was refused, for want of an image to make the copies
  from. They are now those of the pictures kept with its media.
- ⚠️ **A media without a size answers `null`** (2026-12-23) — the `width` and `height` of a sound, of a PDF or of a video were
  read as `0`. `mediaFields()` and `mediaRelationFields()` now read `null` : the size is not known.
- **The media of a resource are read in the skin `default`** (2026-12-23) — `MediaAttachmentsController` gave its model no
  skin, and the model served every field, those kept for the skin `full` included.
- **A plain text keeps its extension when it is saved** (2026-12-23) — a record named `server.log` or `notes.md` was saved as
  `server.log.txt` and `notes.md.txt`. `mediaFileName()` keeps the extensions of `MediaTextExtension::KEPT`. Any other gets
  `.txt`, as before : `page.html` is saved as `page.html.txt`.
- **The models of the media library may read their documents as objects of a class** (2026-12-23) — `oihana/php-schema` has a
  class for each resource of a media library, but the code took the plain objects only (`stdClass`). With `AQL::SCHEMA` on
  the models, a media kept the position of its photo for who may not read it, and lost `can`, `inCatalogue`, `purgeDate`
  and its copies ; an import refused the export of a catalogue. Everything now reads both. A model that declares no class
  answers as before.
  - `MediaRelationTrait` gives their copies to the media of a resource that has a class, which it left out.
  - `MediaProp` takes its names from the constants of `MediaObject` and `MediaFolder`. It gains `CAPTION`, `CLOSING`,
    `EXIF_DATA` and `THUMBNAIL`.
  - Requires `oihana/php-schema` with `MediaFolder::$closing`.
- ⚠️ **The type of a media names its class** (2026-12-23) — `additionalType`, written when a file is sent, was
  `https://schema.org/ImageObject`, `VideoObject`, `AudioObject`, or `MediaObject` for everything else. It is now
  `https://schema.oihana.xyz/` and `ImageObject`, `VideoObject`, `AudioObject`, `PdfObject`, `DocumentObject`,
  `ArchiveObject`, or `MediaObject` for a type of no family : a PDF, a sheet and an archive are told apart.
  - `mediaAdditionalType()` takes the types of file of the media library as its second argument, `MediaTypes`, required.
  - The media already recorded keep their type : an application that chooses a class by it writes them again, from
    `encodingFormat`.
- **A media shown in the record of a resource gives its type** (2026-12-23) — `mediaRelationFields()` reads
  `additionalType` too : a reader tells an image from a video or a PDF without reading its format. Nothing else changes in
  the relation, and `mediaPropertyRelation()` follows, unless it is given its own fields.
- **The holders of a catalogue are read without their model** (2026-12-23) — `MediaCatalogueRights::holders()` and
  `publish()` read the key, the identifier and the fields shown, and nothing else. Read by its model, an account may ask
  for one query more, for data that were not shown.
- **The dates of the shares are read and written by `oihana/php-core`** (2026-12-22) — `MediaMomentTrait` read a date
  (`momentOf()`) and wrote it in UTC (`zulu()`) on its own ; `MediaShares` and `MediaShareLinks` now call
  `parseDateTime()` and `formatDate( $date , DateFormat::ZULU )`, which never throw. The trait keeps `moment()`, the
  current date on the clock of the class. `MediaShareEventsController::momentOf()`, which reads `since` and `until`,
  reads through them too : a moment without an offset is now read in UTC, as the journal says, and no longer in the
  timezone of the server ; a date alone was already. Requires `oihana/php-core` with `formatDate()`.

- **The routes of the visitor of a share link read their link in one place** (2026-12-22) — five routes began with the
  same lines : read the link by its token, answer `404` when it opens nothing, and for three of them `401` without a
  pass. `MediaSharePublicController::visited()` reads the link, for `get()` and `open()` ; `entered()` asks for the pass
  too, for `list()`, `content()` and `archive()`. The answer of a refusal goes in their last argument : without a
  response, `fail()` returns an array, as a link is. `code()` keeps its own entry, for a personal link only. Every route
  answers as before.

- **`MediaSharePublicController` is split into traits, one for each family of routes** (2026-12-22) — the controller of
  the visitor of a share link held 1 683 lines, and the search in a folder shared will add to it. The code is moved, not
  changed : every route answers as before, and the options keep their names.
  - `MediaShareOpenTrait` : `open()` and `code()`, the password and the code of a personal link (`ATTEMPTS`, `CODES`,
    `NOTIFIER`).
  - `MediaShareTreeTrait` : what a link lets read, the queries of the folders and of the media under the folder shared
    (`FOLDERS`, `MEDIAS`).
  - `MediaShareBrowseTrait` : `get()` and `list()`, what is served of a folder and of a media (`URL`).
  - `MediaShareContentTrait` : `content()`, the file whole or by pieces.
  - `MediaShareArchiveTrait` : `archive()`, the zip of a folder (`ARCHIVER`).
  - The class keeps the constructor and what every route shares : the links, the journal, the headers of an answer to a
    visitor, the password asked for.

- **The media controllers name the exceptions their methods let out** (2026-12-22) — the rule of the catalogues reads the
  caller through the users model, which may throw `ArangoException`, `ValidationException`, `ReflectionException` and
  the exceptions of the container : `CatalogueRuleTrait`, `MediaAccountTrait`, `MediaRelationTrait` and
  `MediasController` now say so in their `@throws`. Nothing changes in what they do.

- **`MediasController` is split into traits, one for each family of routes** (2026-12-22) — the class held 1 901 lines,
  and each change of the media library added to it. The code is moved, not changed : every route answers as before.
  - `MediaContentTrait` : `content()`, and the journal of the files read through a share (`EVENTS`).
  - `MediaLinkTrait` : `file()` and `link()`, the signed links and the public address (`LINKS`, `PUBLIC_URL`,
    `PUBLIC_MAX_AGE`).
  - `MediaTrashTrait` : `delete()`, `trash()`, `restore()` and `purge()` (`PURGER`).
  - `MediaMoveTrait` : `move()` (`MOVER`).
  - `MediaUsagesTrait` : `usages()` (`ATTACHER`, `RESOURCES`).

  Each trait reads its options in its own `initialize…()` method, which the constructor calls and which returns the
  controller (`static`), as `initializeMediaRelations()` does ; it holds the constants of its routes : they are read
  through the class as before, `MediasController::LINKS` among them. The class keeps the reading, the sending and the
  change of a record, and the rule they share.

- **`linkRules` is served to who makes a personal link only** (2026-12-22) — a folder or a file told the rules its
  catalogue sets on the links to who could make an ordinary link only, while `canDownload` also binds a personal link :
  in a catalogue that lets the personal links out only, or in a closed folder, an application offered a download the
  creation then refused (`422 downloads`). `linkRules` is now served when `can.shareLink` or `can.shareCode` is true ;
  `passwordRequired` concerns the ordinary links only.
- **The mails of the shares say what was done, and what one may do** (2026-12-21) — « Votre accès : Contribuer » told
  nothing to who had never opened the application, and « Un administrateur est intervenu » neither who, nor what.
  - `MediaSharePhrases`, new : what a share lets someone do, in full sentences, to himself (`own()`) or about someone else
    (`theirs()`), the options `allFiles` and `canShare` included. The mails read it as `access` (`MailVariable::ACCESS`).
  - `MediaShareNotifier` : the subject is « {who} a partagé « {what} » avec vous ». `roleLabel` is still given.
  - `MediaClosedNotifier` : one subject and one sentence for each change, and others for the user whose access is changed or
    removed ; one file is said in the singular. New variables of the template : `subject`, `access`, and `reason`, why
    he is told — empty for who no longer manages the folder. It says that who did it does not see the files only when that is
    so : he may hold a share of the folder himself.
  - ⚠️ The parameters `subject` and `roles` of `MediaClosedNotifier` are gone, for `subjects`, `ownSubjects`, `ownSentences`,
    `reason`, `outside` and `phrases` ; in `sentences`, `%3$s` is now the folder, no longer the role.
- **The media commands name their account with `processUserName()`** (2026-12-20) — `MediasCataloguesCommand` and
  `MediasStoragesCommand` read the account of the server that runs them through `processUserName()` of
  `oihana/php-core`, in place of their own copy. Without the `posix` extension, the trace no longer names the owner of
  the script (`get_current_user()`), which is not who ran it : it names no one.

- ⚠️ **A new role inherits from the base role, and no longer copies the permissions of `guest`** (2026-12-20) —
  `RolesController::post()` makes the role it creates inherit from the base role of the Casbin sync
  (`CasbinPolicySync::inheritBaseRole()`, once the identifier is pinned) where it linked a copy of every permission
  of the default role to it. A permission given to the base role later reaches every role, which a copy never did ;
  a new role holds no permission of its own. `RolesController::DEFAULT_ROLE` and `RolesController::ROLE_HAS_PERMISSIONS`
  are gone with the copy : a project that passed them drops them, and names the base role on its Casbin sync
  (`CasbinPolicySync::BASE_ROLE`) and on `auth:sync:policies` (`AuthSyncPoliciesCommand::BASE_ROLE`). The integration
  test `auth:test:roles` checks the new role holds no permission of its own.

- ⚠️ **A share serves its catalogue named** (2026-12-20) — `catalogue` is an object, `{ _key , name , alternateName ,
  color }`, read from the catalogues `MediaShares` now takes (`$catalogues`, a `MediaCatalogues`), and no longer its
  key alone : a recipient who reads the catalogue through a share only, and does not find it in the list of the
  catalogues, names it. A catalogue that is gone, or no catalogues given, serves `{ _key }`. Every route that serves a
  share changes : a client reads `catalogue._key` where it read `catalogue`.
- ⚠️ **The media library names an account by the `_key` of its user** (2026-12-20) — `author` of a folder, of a link,
  of a catalogue and of a property of media, `publishedBy` and `trashedBy` of a media were the identifier of the token
  (`sub`) ; they are the `_key` of the user, null when a service (M2M) does it. The console names no account : `create`
  of a catalogue or of a storage and `trash` of a catalogue write null where they wrote the user of the server, which
  their trace keeps. **Breaking** — `mediaFields()`, `mediaFolderFields()`, `mediaPropertyFields()` and
  `MediaAttacher::FIELDS` read `owner`, `author`, `contributor`, `service`, `publishedBy` and `trashedBy` as joins
  (`Filter::JOIN`, `Filter::JOINS` for `contributor`) : their model spreads `mediaAccountJoins()` in its
  `AQL::JOINS`, else its query fails. A client reads an object — `{ "_key" , "givenName" , "familyName" }` — in place
  of a text. The values already stored are not touched : a project moves them from the `sub` to the `_key`.
- **`MediaCatalogueRights::holders()` takes the catalogue** (2026-12-20) — a `Catalogue` in place of its key :
  `holders( Catalogue $catalogue , ?Closure $reads = null )`. **Breaking** for a caller that gave the key.
- **A new catalogue goes to several roles** (2026-12-19) — `MediaCatalogueRights` takes `$givenTo`, the names of the
  roles every new catalogue is given to (`[ RoleName::SUPERADMIN ]` by default), in place of `$role`, one name. Its
  `check()` returns the keys of those roles. **Breaking** for a caller that named `$role`.
- **`MediaCatalogueRights` reads the users and the services** (2026-12-19) — three optional edges more,
  `userHasPermissions`, `serviceHasPermissions` and `serviceHasPolicies` : `holders()` reads them, and `revoke()`
  removes the edges of the users and of the services too — before, a catalogue destroyed left them pointing to its
  permissions.
- **Archiving and restoring a catalogue ask for the capability that manages it** (2026-12-19) — `/archive` and
  `/restore` answer `403` without `manage.<key>`, as a change of the catalogue does ; before, reading it was enough.
  `can.archive` says it the same way.

- **`mediaCount` no longer counts the trash** (2026-12-19) — on a catalogue and on a storage, `mediaCount` is the
  count of the media a listing shows, out of the trash, as `unadmittedCount` already was ; the trash is in
  `trashCount`. `usedBytes` keeps the trash : the room the files take until they are purged, as the guard of
  `maxTotalBytes` counts it. `MediaCatalogues::COUNT` and `MediaStorages::COUNT` count out of the trash ;
  `MediaStorages::mediaCount()`, which keeps a storage from being destroyed, still counts the trash, and the message of
  `medias:catalogues destroy` adds both.

- **A catalogue of images names the sizes of its copies** — or says it makes none (`copies` on `none`) : else its
  images would have no copy, and no `thumbnail`, to be shown by. `MediaCatalogues` refuses it with
  `MediaCatalogueRefusedException`, the new reason `MediaCatalogueRefusal::SIZES` (`sizes`), when a catalogue is made or
  imported, and when a writing changes its types, its sizes or its copies (`MediaCatalogues::COPY_RULES`) : a catalogue
  made before keeps its other changes. An SVG has no pixels to copy : a catalogue of SVG only needs no size.
  - **`POST /medias/catalogues`** and **`PATCH /medias/catalogues/{id}`** answer `422`, `reason` : `sizes`.
  - **`Catalogue::lacksSizes()`** — whether a catalogue takes images without the sizes of their copies, nor says it
    makes none ; such a catalogue is still read.
  - **`medias:catalogues list`** gives it the state `no copies` (`MediasCataloguesCommand::NO_COPIES`), and a warning
    that says how to set it right.
- **`purgeDate` is read on every media** (`mediaFields()`) — null out of the trash, like `trashed` and `trashedBy`.
- **`PATCH /medias/catalogues/{id}`** — a change of the rules that a property of media would no longer hold answers
  `409`, `reason` : `properties`, the keys of the properties in `properties`.
- **`MediaCatalogues`** — takes the properties of media that follow it (`MediaCatalogueProperties`, optional) : a
  change of the rules that would break one is refused (`MediaCatalogueRefusedException`, `PROPERTIES`, the keys in
  `properties`) ; `change()` narrows them instead when asked (`$narrow`, what is narrowed in `$narrowed`). The display
  and the storage change without looking at them.
- **`MediaCatalogueRefusedException`** — carries the keys of the properties of media a refusal names (`properties`).
- **`MediaCatalogueRights`** — the model of the permissions removes a document too (`DeleteModel`).
- **`MediaDoctor`** — takes the model of the properties of media (optional) : a property whose catalogues are all
  archived, or not declared, is an alert.
- **`MediaRecorder`** — a file sent to an archived catalogue is refused (`MediaRejection::ARCHIVED_CATALOGUE`).
- **`MediasController::listCatalogues()`** — an archived catalogue leaves the list, as one the caller does not read.
- **`MediaDoctor::alerts()`** — a catalogue whose document cannot be read (`Catalogues::unreadable()`) is an alert,
  as a storage is.
- **`Catalogue`** — a catalogue has a display and flags : `alternateName` and `description` (a text, or a text by
  language), `order` (its rank ; null after the others), `active` (false for an archived catalogue : its media are
  still read, it takes no new one), `system` and `protected`. `name` is its handle, its key when it gives none ;
  `labels( $language )` gives the label a reader sees, always by language — its name when it gives none.
  `Catalogue::KEYS`, the keys a block or a document may hold, is public.
- **`Catalogues`** — the register is built from the documents of the base too, `Catalogues::fromDocuments()`, in their
  `order` then by key : a document that cannot be read is set apart (`unreadable()`) rather than refused, so the other
  catalogues stay usable. An archived catalogue stays in the register (`isActive()` ; `active()` leaves it out).
  `fromConfig()` stays, to read a seed.
- **`MediaRecorder`**, **`MediaCopier`** — an optional `alerter` is told when a file, or a copy, is refused for want of
  room, just before the refusal goes on its way.
- **`MediaDoctor::alerts()`** — leaves the room out with `room : false`. **`MediasDoctorCommand`** : when its doctor has
  an alerter, the room goes by the email of the media library and is no failure — one email a problem — ; it is a
  failure again when that email cannot leave. Without an alerter, nothing changes.

- ⚠️ **Breaking** — the room of the storages is read from the register `Storages`, storage by storage : the argument
  `minFreeBytes` of `MediaRecorder` and `MediaCopier` and the argument `alertFreeBytes` of `MediaDoctor` are removed.
  A definition passes them to `Storages` (`fromConfig()` reads them from the section `[medias]` as before) ;
  `MediaCopier::make()` takes the room of the storage of its copies.
- What a reader of the media library sees of a record — the position of a photo out of it without the capability, its
  copies in it — moves from `MediasController` to `MediaPresentationTrait`, shared with `MediaAttachmentsController`.
  Nothing changes for a reader.
- The way in of a file moves from `MediasController::post()` to `MediaUploadTrait` (`receive()`), shared with
  `MediaAttachmentsController`. Nothing changes for a caller of `POST /medias`.
- The controllers and the commands of the media library read their services with `resolveDependency()` of
  `oihana/php-core` (`d0fda98` or later), which returns an object given as it came : an option holds the instance or
  the identifier of its service, as before.
- The rule of a query of the records — the catalogues the caller reads, the trash kept out unless the query asks for
  it — moves from `MediasController::beforeModelCall()` to `CatalogueRuleTrait::addMediaRule()`, shared with
  `MediaAttachmentsController`. Nothing changes for a reader.
- **The variables of the e-mail templates are constants** : `oihana\api\mail\enums\MailVariable` names every
  variable a template reads (`firstName`, `verifyLink`, `supportEmail`…) — the contract with the templates the application
  provides. The change of e-mail, the invitation, the reset of a password and the notice of a changed password build
  their variables with it ; `MailerService` logs its context and `EmailTemplateRenderer` sets the Twig options through
  private constants. Every value is unchanged : the e-mails are the same.
- **The keys the auth controllers answer and log are constants.** The keys of the bodies go through the schema
  constants (`Oihana`, `Schema`, `Invitation`, `Service`), `Output`, `PermissionEffect::ALLOW`, `SensitiveBodyField` and
  `SensitiveQueryParameter` where they exist, and through new classes where they did not : `AuthResponse` (the keys no
  schema names : `revoked`, `cancelled`, `canRetry`, `expiresInSec`, `inviterName`), `PasswordResetSummary` (what
  `performPasswordReset()` answers), `ZitadelPasswordBranch` (the keys of the `zitadelOutcomes()` table),
  `PasswordLogField` and `PasswordLogOutcome` (the log lines of the public reset and of the password-changed webhook),
  `RouteArgument` (`activityId`, `serviceId`, `sessionId`) and `AuditResource` (`services`). `buildSessionCookieParams()`
  writes its keys with `SessionCookieParam` of `oihana/php-http` (`338967e` or later). New public constants :
  `ServicesController::DISABLED_REASON_ADMIN_REVOKED`, `ZitadelServiceTrait::UNNAMED_SERVICE`,
  `UsersInviteController::STATUS_ACTIVATED`, `PublicPasswordResetController::AUDIT_EVENT`, and the `VIEW_*` variables of
  `LogsController`. Every value is unchanged : the responses, the logs and the views are the same.
- **The keys the auth commands build and read are constants.** The fields of the documents go through `Schema`,
  `Oihana`, `Session` and `Zitadel` (`username`, `displayName`), the language of a description through `ISO639_1`, the skin
  through `Skin::FULL`, the effect through `PermissionEffect::ALLOW`, the results of Zitadel through `ZitadelOutput`, the
  type of a new collection through `CollectionField` and `CollectionType`, and the columns of a Casbin rule through
  `ArangoCasbinAdapter::KEYS` where the commands list them. New classes `CasbinRuleField` (`ptype`, `v0` … `v5`) and
  `CasbinPolicyType` (`p`, `g`) write the rules `AuthSyncPoliciesCommand` builds, and `AuthRbacPurgeOrphansCommand`
  sorts its rows with `CasbinPolicyType` instead of its own private copies ; `AuditResource::USERS` joins `SERVICES`.
  `AuditLog::PURGE_AT` names the field the TTL index of the audit reads, and `AuthRoutesDumpCommand::FIELD_PERMISSION`
  the permission column of the dump. The rows, buckets and counters that never leave a command are its private
  constants. Every value is unchanged : the documents, the rules, the indexes and the output are the same.
- **What the Zitadel client returns is read through its constants, and the default roles are named once.** The
  `userId`, `keyId` and `keyfile` of the objects `oihana/php-zitadel` builds are read through `Zitadel::USER_ID`,
  `KEY_ID` and `KEYFILE`, and the keyfile of a new service through `Oihana::KEYFILE`, the key it was written under. The
  new `RoleName` holds `GUEST` and `SUPERADMIN`, the roles the controllers and the commands fall back to when the
  configuration names none ; `SuperadminGuardTrait` and `AuthEdgesController` compare with it. Every value is unchanged.
- **The end-to-end test commands read and write their keys through constants — first part.** The shared traits
  (`ApiClientTrait`, `ApiAssertionsTrait`, `ApiTestHousekeepingTrait`), `TestSmtpCommand` and the commands of the
  sessions, invitations, password reset, Zitadel webhook, service proof of concept and field gating : the fields go
  through `Schema`, `Oihana` and `Session`, the Guzzle options through `GuzzleOption`, the claims of a token through
  `JwtClaim`, the rows of `[smtp]` the command prints through `Config`. The state the steps of a command share and the
  fields of the Zitadel event the webhook command forges are private constants. Every value is unchanged.
- **The end-to-end test commands read and write their keys through constants — second part.** The commands of the
  users, their status, their sessions, their email and password, the profiles, the identities and `/me` : the fields
  go through `Schema`, `Oihana` and `Session`, the bodies the routes read through the constants of their controllers
  (`UsersController::SEND_INVITATION_KEY`, `PROFILE_KEY`, `OWNER_KEY`, `ACTOR_LEVEL`, `TARGET_LEVEL`) and
  `SensitiveBodyField`, the answers of Zitadel through `ZitadelOutput`. The values the steps expect go through
  `UserStatus`, `InvitationStatus`, `Invitation`, `SessionRevocationReason`, `ApiReason`, `HttpMethod`, `HashAlgorithm`
  and `RoleName`. The state the steps of a command share is private constants. The names of the parameters of the AQL
  queries stay as they are. Every value is unchanged.
- **The end-to-end test commands read and write their keys through constants — third part.** The commands of the
  roles, the permissions, the policies, the services, `/me/services` and the probe of a service : the fields go
  through `Schema` and `Oihana`, the fields of a keyfile through `Keyfile`, the claims of a token through `JwtClaim`,
  the filter the probe sends through `FilterParam` and `FilterComparator`. The verbs go through `HttpMethod`, the names
  of the default roles through `RoleName`, the identifier of a role through `RolesController::IDENTIFIER_PREFIX`. The
  state the steps of a command share, the counters of the probe and the keys of its rows are private constants. The
  names of the parameters of the AQL queries stay as they are. Every value is unchanged.
- The end-to-end commands of the roles, the permissions and the policies name the caller by its email — by its key when
  it has none —, as the command of the users does : they read its `name`, which `/me` does not give, and printed
  `Authenticated as unknown`.
- `purgeDate`, the day a media of the trash will be purged, is written to the second — `2027-02-11T09:30:00Z` —, the
  form of `trashed` beside it and of every date the model reads ; it carried the milliseconds of `now()`
  (`2027-02-11T09:30:00.000Z`). `mediaPurgeDate()` formats it with `DateFormat::ZULU` of `oihana/php-core` (`5fc5abd`
  or later). Its value does not change, only its form.
- The rule of the catalogues of `MediasController` moves to `CatalogueRuleTrait`, for the controllers of the media
  library to share it : the register of the catalogues and its option (`initializeCatalogues()`), the catalogues the
  caller may read (`readableCatalogues()`), the condition `doc.catalogue IN @<bind>` (`addCatalogueRule()`), a
  capability of the caller (`granted()`) and the key of a route (`keyOf()`). No behaviour changes.
- The usage examples of `AuthProtectUserCommand`, `AuthUsersForceDeleteCommand` and `AuthSuperadminDeleteCommand` take a
  fictional email and fictional keys, and `UsersControllerTest` writes its emails under `example.com`, a domain reserved
  for examples, where it used `test.com`.
- The commands of the accounts and of Zitadel are covered : `auth:superadmin:create`, `auth:superadmin:delete`,
  `auth:protect:user`, `auth:users:force-delete`, the two Zitadel orphan cleanups, the OAuth clients sync, the drop
  of the applications, the three backfills, `auth:invitations:resync` and `auth:setup`. Each runs its `execute()`
  under `CommandTester`, built with an empty container and its stand-in models, Zitadel client or resolver given
  in `$init` ; the commands writing raw AQL run through a subclass that answers their reads and records their
  writes. Two lines stay uncovered, no input reaching them : the missing audit model in
  `AuthSuperadminDeleteCommand::writeAuditLog()`, which `execute()` refuses earlier, and a role without key in the
  deletion loop of `AuthZitadelCleanupOrphanRolesCommand`, filtered out before it.
- Five comments no longer send the reader to working notes that are not part of the package : `CurrentUserTrait`,
  `LevelHierarchyGuardTrait`, `ServicesActivitiesController`, `AuthTestFieldGatingCommand` and the essay of
  `ExpirationResolverTrait`. Each keeps what it explains.
- The answer of a password surface to the outcome of Zitadel is written once. `ZitadelPasswordOutcomeTrait` gains
  `answerPasswordOutcome()` — the audit, then `204` or the refusal — and names its generic message `PASSWORD_REJECTED` ;
  `InvitationAcceptPasswordController`, `MePasswordController` and `PasswordResetConfirmController` call it, where
  the same twenty-three lines were written three times. No behaviour changes.
- The refusal of a protected service is written once. `ServiceProtectionTrait` gains `isDeactivation()` and
  `refuseProtectedService()`, and names its verbs `VERB_DELETE`, `VERB_DEACTIVATE` and `VERB_MODIFY` ;
  `ServicesController` and `MeServicesController` call them in `patch()` and `delete()`, where the same eighteen
  lines were written four times. No behaviour changes.
- The services, the roles, the policies, `/me`, the passwords and the sessions are covered : `ServicesController`,
  `MeServicesController`, `UserServicesController`, `RolesController`, `PoliciesController`, `PermissionsController`,
  `AuthEdgesController`, `MeController`, `MePropertyController`, `MePermissionsController`, the `*Activities` and
  `*PermissionsEffective` controllers, the `MePassword*`, `PasswordReset*`, `PublicPasswordReset` and
  `UsersPasswordReset` controllers, `MeSessionsController`, `UsersSessionsController`, the webhook
  `ZitadelPasswordChanged`, and the traits they use. Every constructor is built with its real keys ; the Zitadel
  client, the models, the enforcer and the mailer are stand-ins. Two defensive `catch` stay uncovered, no input
  reaching them : the missing source of randomness in `PublicPasswordResetController::simulateDelay()`, and a date
  that `ExpirationResolverTrait` validates and `DateTime` then refuses.
- The loops that only look for an element are written with the functions of PHP 8.4 : `array_any()` in
  `Catalogue::takesImages()`, `zitadelStateIsDisabled()`, `AuditLog::isExcluded()`, `Idempotency::isRequired()`,
  the allowed IPs of `CheckJwtAuthentication`, and three checks of the live auth test commands ; `array_all()` in
  `sameStructure()`. No behaviour changes. A loop that retries a call, reads the model, or returns another value
  than the element found keeps its `foreach`.
- The change of e-mail names its keys by constants. A new class `oihana\api\enums\EmailChangeResult` holds the
  two keys of a step's result (`OK`, `USER`), read by `MeEmailController` and `UsersEmailController` ; the three keys
  of a refusal are those of `Output` (`STATUS`, `REASON`, `DETAILS`). `EmailChangeTrait` reads its configuration
  through `Config::VERIFY_URL` and `Config::EXPIRATION`, and the fields of a user through `Schema` and `User`. Its
  calls to `update()` name the document `Arango::DOC`, as every other parameter of a model — `AQL::DOC` stays for the
  variable of an AQL query. No behaviour changes.
- The users, the invitations and the change of e-mail are covered : `UsersController`, `UserStatusController`,
  `UsersInviteController`, the `Invitation*` controllers, `MeEmailController`, `UsersEmailController`, and the traits
  `EmailChangeTrait`, `UsersProfileCreationTrait`, `LevelHierarchyGuardTrait`, `UsersZitadelSyncTrait`,
  `UsersRoleAssignmentTrait`, `UsersInvitationTrait`. Every constructor is built with its real keys ; the Zitadel
  client, the models and the mailer are stand-ins. Only the « last superadmin » branch of `UsersController::delete()`
  stays uncovered : the superadmin guard before it already answers every superadmin.
- The middlewares are fully covered. `CheckJwtAuthenticationProcessTest` sends real signed tokens through
  `process()` — the issuer and the audience, a service and its owner, the session of a user and its lazy creation, the
  sid of the id_token, the renewal of an expired cookie — where the other essays took its parts one by one.
  `Authorized`, `LogStatus` and `Retired` get their first essays, and every middleware an essay of its constructor :
  the settings it reads, and the defaults a mistyped one falls back on.
- The messages of the package no longer name `bun` nor the console commands of the calling project : these
  belong to the application, which names each command when it builds it. A message says what to do instead.
  Fourteen strings change : the `details` of four 403 answers of the API about the superadmin (« Use the superadmin
  delete console command. »), a warning of the log, the header written in the compiled configuration (« Compiled
  from config.toml — never edit : change the TOML, then compile it again. »), and the console messages of the
  configuration, setup, superadmin, rbac and live role test commands. `PackageWordingTest` holds the rule : no
  string of `src/` names `bun` ; the comments are left out.
- `CallbackController` takes the HTTP client of its token exchange from a `tokenClient` property, as
  `CheckJwtAuthentication` does for the renewal : null builds the default client, so nothing changes in
  production, and a test gives it a Guzzle mock handler. The successful exchange is now covered — the code and its
  PKCE proof sent, the two cookies, the id_token kept, the login state consumed, the redirection — and the
  controllers at the root of `controllers` are fully covered.
- The prefixes of a Casbin subject come from `oihana\auth\enums\CasbinSubject` (`oihana/php-auth`) : `n_` and
  `service:` are no longer written in the package. `AuthTestUsersCommand` calls `casbinSafeSubject()` where it copied
  its rule twice — the day the rule changes, the copy would have looked for a subject that is not there.
  `AuthRbacPurgeOrphansCommand` drops its private `SERVICE_SUBJECT_PREFIX` and `USER_SUBJECT_PREFIX` ;
  `CheckJwtAuthentication`, `AuthSyncPoliciesCommand` and `ServicesPermissionsEffectiveController` build the subject
  of a service from `CasbinSubject::SERVICE_PREFIX`. No subject changes.

### Removed

- **The media library, now `oihana/php-medias`** (2026-12-27) — it was half of this package, and nobody could use it without
  the rest. This package now requires `oihana/php-medias`, and uses it for the photo of an account and for the icon of a role or
  of a policy. Nothing changes in the routes, the answers, the data or the commands. The entries above that speak of the media
  library tell what went with it.
  - `oihana\api\medias\…` is now `oihana\medias\…`, and `oihana\api\commands\medias\…` is now `oihana\medias\commands\…` : a
    class, a function or a constant keeps its name.
  - `helpers\alerts\alertOrigin()` is gone too : it is `oihana\commands\helpers\alertOrigin()`, of `oihana/php-commands`.
  - `ext-zip` and `ext-zlib` are no longer required by this package, nor `ext-imagick` suggested : `oihana/php-medias` asks for
    them.

  ⚠️ **BREAKING** — an application renames these namespaces in its code and its definitions when it updates, and requires
  `oihana/php-medias` itself when it names it. An option keeps its value : a configuration has nothing to change.
- **What moved with the media library, or to the library it belongs to** (2026-12-27) :
  - `mail\helpers\maskEmailsIn()` is now `oihana\masking\maskEmailsIn()`, of `oihana/php-masking` ;
  - `http\GeneratorStream` is now `medias\http\GeneratorStream` ;
  - the variables only the mails of the media library use leave `MailVariable` for `MediaMailVariable`, with the same values ;
  - `AuditResource::MEDIAS` is gone : the commands of the media library name their own resource, `medias`.
- **No permission lifts the rule of the role levels any more** (2026-12-27) — `users:bypass.level.hierarchy` was meant to let
  an account act on another of its level or above. The guard read it through the capabilities of the controller : the
  controllers of the email and of the photo have none, the one of the services checks `/services`, and the one of the users
  worked only when its capabilities were declared on `/users`, which nothing said. A right one believes given, and that opens
  nothing, is worse than none.
  - `LevelHierarchyGuardTrait` loses `LEVEL_HIERARCHY_BYPASS_SUBJECT`, `$levelHierarchyBypassSubject` and
    `initializeLevelHierarchy()`. `ensureLevelHierarchy()` compares the two levels, and nothing else.
  - `command:auth:test:users` loses its step 16f, which a superadmin always skipped, and the two options it alone read :
    `AuthTestUsersCommand::PERMISSIONS_COLLECTION` and `AuthTestUsersCommand::USER_HAS_PERMISSIONS_EDGE`.
  - The refusal does not change : `403`, `level_hierarchy_violation`, `actor_level`, `target_level`.

  ⚠️ **BREAKING** — an application takes these three constants out of its definitions before it updates, otherwise its
  container fails. To remove an account nobody may touch, `command:auth:users:force-delete` stays.
- **The former reading of the catalogues** (2026-12-19) — `MediasController::listCatalogues()` and
  `MediasController::LIST_CATALOGUES`, with what served it only : the function `mediaCatalogueFields()` and the
  enumeration `MediaCatalogueField` (`can`, `total`). It answered `GET /medias/catalogues` while the catalogues were
  declared in the configuration ; `MediaCataloguesController` serves that route since they live in the base, with the
  whole record of a catalogue. The method was mounted on no route any more, and described an answer — `key`, `name`
  holding the label, `total` — no client receives. **Breaking** for a project that still calls it : mount
  `MediaCataloguesController` on `GET /medias/catalogues`. Its case « a catalogue that is not public publishes
  nothing » now lives in the tests of `MediaCataloguesController`.
- **The « last superadmin » guard of `UsersController::delete()`**, with `ApiReason::LAST_SUPERADMIN` and
  `SuperadminGuardTrait::countSuperadminUsers()`, which only served it. The guard could never answer : the superadmin
  guard before it already refuses, in `403` `superadmin_immutable_via_api`, the deletion of any superadmin — the last
  one included. It still cost two reads of the database on every `DELETE /users/{id}` of another user. The reason
  `last_superadmin` was never sent.

### Security

- **The protection of the services reads the ids of the query string.** `ServiceProtectionTrait::getProtectionReason()`
  checked the id of the route only : with `RouteFlag::DELETE_MULTIPLE`, `DELETE /services?id=…` removed a protected
  service from Zitadel and from the collection. It reads the ids through `DeletedIdsTrait`, as the roles and the
  policies do, and takes the request as its first argument.

- **The protection of the roles and the policies reads the ids of the query string.** `RolesController::delete()` and
  `PoliciesController::delete()` checked the id of the route only, while the generic delete also removes the ids of
  `?id=1,2` when the route is mounted with `RouteFlag::DELETE_MULTIPLE` : `DELETE /roles?id=…` removed a protected
  role. A new trait `oihana\api\controllers\traits\DeletedIdsTrait` reads the ids the way the generic delete does,
  for both guards.

### Fixed

- **`command:auth:test:roles` no longer fails on a role without permissions** (2027-01-01) — a new role is born without any since it
  inherits from the base role, and the API answers a null result for an empty list, where the step 11b waited for an array. The list
  is now read while the role holds a permission too, which must be in it.
- **The live tests of the roles, the permissions and the policies stop on a token the API refuses** (2027-01-01) — the API answers
  `401` with a body, which they took for an account : they wrote « Authenticated as » with no name, then ran every step for nothing,
  with a warning of PHP. They now check that `/me` gives an account, as the other commands do.
- **A session closed by `command:auth:sessions:reconcile` stays in the base** (2027-01-01) — it kept its date of expiration, at which
  the base removed it, and the reason of its closing, `orphaned`, with it. `expiresAt` is now emptied, as for any session closed.
- **Two requests at the same moment on an account no longer leave links that do not work** (2026-12-31) — Zitadel keeps one code of
  each kind per account, and a new code replaces the former. When two administrators invited the same person at the same moment, or
  when somebody asked twice for a change of address, two emails left, and sometimes none of the two links worked.
  - Sending an invitation, and asking for a change of address, cancelling it or confirming it, claim the account first. A second
    request is refused at once : `409` `account_busy` (`ApiReason::ACCOUNT_BUSY`). The account is given back at the end, even on an
    error, and after a minute when the process died.
  - An invitation that left is not sent again for a minute : `409` `invitation_just_sent` (`ApiReason::INVITATION_JUST_SENT`). When
    the email did not leave, it can be sent again at once.
  - Confirming a change of address answers `account_busy` only to who holds the code. Anybody else is told
    `invalid_or_expired_code`, as before.
  - `AccountReservationTrait` holds the claim, in the store of the `Idempotency-Key` header.

  ⚠️ The definitions of `UsersInviteController`, `MeEmailController` and `UsersEmailController` have to give `ACCOUNT_RESERVATIONS`,
  an `IdempotencyStore`. Without it, the account is not claimed, as before. The minute between two invitations needs nothing.
- **The draft of a legal text is no longer overwritten by who read it before** (2026-12-31) — two people opened the same draft, and
  each one corrected a language. A language is sent with the others, so the second save put back the text the first one had just
  corrected, and both were told it was saved. In the same way, a page left open gave up the work of somebody else, and saving while
  the draft was published began a new one with the former text.
  - `PATCH /legal/{id}/draft` takes `modified`, the date of the draft that was read, and `DELETE /legal/{id}/draft` takes it in the
    query, `?modified=`. It is the rule of the help guides, and the one `POST /legal/{id}/publish` already had.
  - When the draft changed since, was published or given up, or when somebody began one meanwhile, nothing is written : `409`
    `legal_draft_changed`. The base looks at the date when it writes, so that of two requests at the same moment one is refused.
  - Without `modified`, `PATCH` only begins a draft, and is refused when there is one. `DELETE` is refused too.

  ⚠️ A client that writes a draft without `modified` receives `409` as soon as the draft exists : it has to send the date it read.
  It cannot do so before this version, which refused the field with `422`.

  ⚠️ `LegalRegister::write()` takes `$modified` before `$by`, and `LegalRegister::discard()` takes it after the name.
- **A request is no longer refused because of the value it holds** (2026-12-31) — `casbinRoutePattern()` found the permission of a
  request by looking for the values of its arguments in the path. A value equal to a word of the route, or to another value, was
  replaced at both places : `/legal/retire/retire` became `/legal/:id/:id`, and `/roles/7/permissions/7` became
  `/roles/:id/permissions/:id`. No permission has this object, and everybody was refused (`403`), the superadmin too.
  - The template is now read from the pattern of the route, as `auth:generate:permissions` reads it to write the permissions.
  - `casbinCanonicalisePath()` does not change. It is used only when the pattern does not match the path, as behind a base path.
- **An account enabled again is no longer removed by the purge that was running** (2026-12-31) — `auth:users:purge` reads the
  accounts disabled for long, then removes them one by one. One that somebody enabled in between was removed all the same, here and
  on Zitadel, after the answer had said it was enabled.
  - The base now removes an account only while it is still disabled, since the same date, and not protected. Otherwise nothing of it
    is touched : the report says it is kept, and its trace in the audit is corrected.
  - The account goes first, then the account of Zitadel, the invitations and the sessions. Zitadel went first until now. When a
    listener of the removal fails, the rest goes all the same, and the command ends on a failure as before.
  - `PATCH /users/{id}/status` answers `404` when the account was removed since it was read. It answered as if the status had been
    written.

  ⚠️ A purge cut short between the two removals leaves the account of Zitadel, which no later run removes. Nobody enters with it : the
  API no longer knows the account.
- **Renewing the key of a service answers its new `clientId`** (2026-12-31) — the answer carried the new `keyId` beside the
  `clientId` read before the renewal, whereas the row holds the same value in both. It now says what the row says.
- **Giving up the draft of a help guide no longer erases what somebody else has just written** (2026-12-30) — `DELETE /help/{id}/draft`
  erased the draft whatever it had become : a page opened before a colleague wrote erased their text. It now asks for the date of the
  draft that was shown, `?modified=…`, as writing and publishing do. Without it, or when the draft changed, the answer is `409`
  `help_draft_changed`, and nothing is erased. `HelpRegister::discard()` receives this date.
- **Closing the sessions of an account that is already locked is no longer told as a failure** (2026-12-30) — the API locks the
  account in Zitadel, then unlocks it at once. It expected a `409` when the account was locked already, or deactivated : Zitadel
  answers a `400`. `UserTokensRevokerTrait` now reads the identifier of the error (`ZitadelErrorId::USER_NOT_LOCKABLE`), and
  writes a warning where it wrote an error. The account is left as it is, as before.
  - The unlock had the same defect : when the answer to a first one was lost, the next one was told that the account is not
    locked, and the log said that it was left locked, to be unlocked by hand. That answer (`ZitadelErrorId::USER_NOT_LOCKED`) is
    now a success.
  - Any other `400` stays an error. `ZitadelClient` still writes its own line for each answer that is an error.
- **An event of Zitadel received twice is handled once** (2026-12-29) — `ZitadelPasswordChangedWebhookController` looked for the
  number of the event, and Zitadel gives none : every delivery was handled, and the person could receive the email « password
  changed » twice. `ZitadelEvent`, new, makes one of the instance, the account and the rank of the event.
  - An event whose handling failed is given back (`WebhookIdempotency::release()`), so that its next delivery is handled.
  - `WebhookIdempotency::reserve()` answers `false` only when the event was already received. When Memcached did not answer, it
    took a new event for a duplicate : the sessions would have stayed open after a change of password.
  - `auth:test:webhook:password-changed` sends the body Zitadel sends. It added a number of its own, which hid the defect.
- **`SessionsController` shows the photo of each person** (2026-12-29) — it took a person given as an object alone, while a model
  gives an array : no photo was shown. Both now receive theirs.
- **`auth:test:sessions:anonymize` reads the hash it checks** (2026-12-29) — it read the sessions as their model serves them. A
  model that keeps `tokenHash` for itself made the check pass without looking : a field that is not read looks like one that
  was cleared. The command now names the fields it reads.
- **A revoked session tells the account as it is now** (2026-12-29) — `CheckJwtAuthentication` trusted the reason written on
  the session when it was revoked, and looked at the account only without one. An account disabled then activated again was
  still told `account_disabled` with its former token, and an account disabled after its session was closed was told
  `session_expired`. The status of the account now decides alone, whether the session is found or not.

  An application whose model does not serve `revocationReason` sees no difference : the account already decided there.
- **A retired version answers `410 Gone`, with the reason `retired`** (2026-12-28) — `Retired` answered `301 Moved Permanently`,
  which announces a new address, and gave none ; it had no `reason` either, unlike the other refusals. A client now reads
  `ApiReason::RETIRED`. The sentence that names the version to use instead does not change.
- **`auth:sessions:anonymize` takes a session opened without a user agent** (2026-12-28) — a session without a user agent
  passed for a session already anonymized. A client may send none : the session kept its whole IP address and its identifier
  until it was purged. A session is now left alone when it has neither a user agent nor a token hash. No session is anonymized
  twice : the command has always cleared both.
  - `auth:test:sessions:anonymize` opens one, and its session already anonymized no longer has a token hash.
- **The coverage counts the tests of the photos and of the icons again** (2026-12-28) — four test classes said they cover classes that moved to
  `oihana/php-medias`, and `AuthTestServiceProbeCommandTest` a command the coverage leaves out. PHPUnit gave 58 warnings, ended
  `composer coverage` in failure, and dropped what these tests run. They now name the classes of this package alone.
- **`auth:audit:anonymize` takes every old audit log** (2026-12-28) — it took the ones that carry an `agent` alone, since that was how it
  told a trace it had already done. The try of a password, the refusal of an account the API does not know and the trace of a command
  carry none : they kept their IP, their identifier, the name of an account of the server or the emails of a superadmin.
  - A trace now carries the date it was anonymized, `anonymized`. A trace without it is taken once it is old enough.
  - `actor`, `errorMessage`, `reason`, `result` and `target` are cleared, as `object` was. The action, the resource, the date and the
    `outcome` stay.

  ⚠️ A trace anonymized before has no such date : it is taken once more, and its `identifier`, a hash, is hashed again. Give it
  the date first, for example its `modified`.
- **The tests of the GDPR commands no longer touch the real rows** (2026-12-28) — `auth:test:audit:anonymize`,
  `auth:test:sessions:anonymize` and `auth:test:sessions:purge` insert old rows, then run the real command on the whole collection. They
  gave it a threshold of one day, or sixty : every real audit log and every real revoked session older than that was anonymized, or
  purged, with the fixtures. The fixtures are now 20 000 days old and the threshold is 10 000 days, an age no real row reaches.
  - The two numbers live in `FarPastFixturesTrait`. `ANONYMIZE_THRESHOLD_DAYS`, `PURGE_THRESHOLD_DAYS`, `OLD_CREATED_DAYS` and
    `OLD_REVOKED_AT_DAYS` are gone from the three commands.

  ⚠️ What these tests anonymized or purged before does not come back.
- **A resource without a label is told by its `name`** (2026-12-26) — `GET /medias/{id}/usages` reads the label its type names,
  `alternateName` for a role or a catalogue. It may be left out : the name was then `null`, which says that the caller may not read the
  resource. `null` is now kept for that, and for a resource that is gone. The media a property no longer takes are named the same way.
- **What a rule no longer names is gone** (2026-12-26) — the base merges an object with the one that is there. A catalogue that kept the
  author and the place of its photos, sent back `photoData` with the author alone, went on keeping the place : the answer to the
  request, and every photo after it, still did. `MediaProperties`, `MediaCatalogues` and `MediaStorages` now write an object in place
  of the one that is there (`mergeObjects : false`) : `photoData`, `captures`, `security`, and the labels by language.
  - A field the body does not name stays as it is, as before.
  - An import that takes a rule out is told `updated` once, then `unchanged`.

  ⚠️ A label is replaced whole too : `alternateName : { "fr" : "Affiches" }` takes the English one out. Send every language.
- **`auth:generate:permissions` writes the path a request has** (2026-12-26) — an optional segment, `/users[/{id}]`, left a
  bracket in the subject and in the path : `users[:delete` on `/users[/:id]`, a permission no request can match. Each path the
  route serves is now read, `/users/:id` first. A placeholder without constraint, `{slug}`, or with a quantifier, `{year:[0-9]{4}}`,
  is now written `:slug` and `:year`, as the seeds do.
  - A path whose subject is already taken by another one was left out in silence. The command now names it.
  - The French text of a creation has its accent : « Créer ».
- **Two files kept with a media at the same instant no longer erase each other** (2026-12-25) — the picture of a media was
  written by reading the list of its files, then writing the whole list again : of two requests that read it together, the
  second put back what it had read, and the record no longer named the file of the first. The base now changes the one entry
  in a single query (`mediaCompanionsExpression()`), for a picture as for subtitles, and the file replaced is the one the base
  says it was. A media erased while its picture is received answers `404`, and leaves no file behind.
- **A media without a file here no longer weighs 0 bytes** (2026-12-25) — the record of a video of another site answered
  `"contentSize" : 0`, as if its file were empty. `mediaFields()` now reads the size as it reads `width` and `height` : null
  when it is not known, and so left out of the answer. A file the API keeps still tells its size.
- **The broken links of a type are those of this type** (2026-12-24) — `MediaAttacher::broken( $type )` also returned the
  links of the other types whose resource was gone, and `detachBroken( $type )` removed them : the type was only applied to
  the links whose media was gone. `mediaBrokenLinkCondition()` now holds its own parentheses. Without a type, nothing changes.
- **A voice recorded in a browser is a sound, and the files of Apple enter the media library** (2026-12-24) — an MP4 and a
  WebM may hold a film, or a sound alone, and `finfo` says a video for both : a voice was filed with the videos, and a
  catalogue of sounds refused it. An M4A and an M4V of Apple were refused everywhere, for the name `finfo` gives them.
  - `MediaRecorder` reads the tracks of the file (`getSoundMimeType()`) : a sound without pictures is `audio/mp4` or
    `audio/webm`, an `AudioObject`. As for a text, this type counts when the catalogue, the media library and the property
    all take it : a catalogue of videos alone still takes a voice, as a video. The name of the file does not count, and a
    file that is cut keeps the type `finfo` gives.
  - `audio/webm` enters `MediaTypes::REPERTOIRE`, and so what `audio/*` covers. Its extension is `webm`, as for `video/webm`.
  - `mediaFileName()` keeps `.mp4` for a sound in an MP4, and `.m4v` for a film : `note.mp4` is not saved as `note.mp4.m4a`.

  ⚠️ It needs `oihana/php-files` at `52da17b`. The media already stored keep their type : a voice filed with the videos
  stays there until it is sent again.
- **The test suite passes again on GitHub Actions** (2026-12-24) — the test of a picture with too many pixels gave one of
  50,000 pixels wide. On Ubuntu, ImageMagick refuses to read an image with a side above 16,000 pixels : the picture was
  refused as unreadable, before its pixels were counted. The test now gives 10,000 × 5,001 pixels. The code does not change.
- **A published media stops being public when its rights of use end** (2026-12-24) — the record of a media holds the end of its
  rights, `expires`, and nothing read it : a photo bought until March stayed on `GET /files/{id}` in April. Now, once that
  moment has passed :
  - `GET /files/{id}` answers `404`, its copies too, and the records give the addresses that ask for a token. The publication is
    paused, not removed : a later end opens the media again, at the same address. The signed links and the share links have
    their own end, and do not change ;
  - before it, `Cache-Control` never keeps the file longer than the rights last ;
  - `PATCH /medias/{id}` refuses to publish the media : `409`, `reason` = `rightsEnded` (`MediaRejection::RIGHTS_ENDED`). The end the
    same body gives counts.

  `expires` is now stored as a moment in UTC : `tomorrow` was kept as it was written, and moved every day. A date without an hour
  is the start of that day in UTC, as for the shares. The dates already stored are still read.

  `mediaRelationFields()` reads `expires`, so that a media shown in the record of a resource follows the same rule ;
  `MediaRelationTrait` takes it out of the answer. New function : `mediaRightsLeft()`, the seconds the rights still last.
- **An RTF enters the media library** (2026-12-23) — it was in the list of the types, and refused every time : `finfo` calls it
  `text/rtf`, which nothing linked with `application/rtf`. The fix is in `oihana/php-files`, at `c66e9dc`.
- **An account can be named on a media again** (2026-12-23) — `PATCH /medias/{id}` answered `422` for every `owner`,
  `author` and `contributor` : `existByKey()` of `oihana/php-arango` never found the user. The fix is in that library, at
  `4217b73`. A test now asks a real users model, where the stand-in of the others answered in its place.
- **`auth:rbac:purge:orphans` keeps the inheritance of the roles** (2026-12-23) — the row that makes a live role inherit
  from the base role was listed as an orphan, for want of a user of that name : `--force` removed it, and every role lost
  the rights of the base role until the next `auth:sync:policies`. The row of a deleted role, or of a deleted base role, is
  still an orphan. The category reads « holder missing, a user or a role ».
- **A service made on `/me/services` belongs to the active API, and its `expiresAt` is checked** (2026-12-23) — unlike
  `POST /services`, the self-service creation wrote no link to the API, so the `domain` of the service stayed empty, and
  handed `expiresAt` over without reading it.
  - `isPartOf` is the key of the active API, whatever the body names, once `MeServicesController` is given `APIS_MODEL` and
    `DEFAULT_IDENTIFIER`. Without them, it is left out.
  - `expiresAt` is read as on `POST /services` : a date or a duration, `400` with the reason `EXPIRATION_INVALID` when it is
    neither. `DEFAULT_EXPIRATION` gives the default duration.
  - `ExpirationResolverTrait` holds what both controllers share : `DEFAULT_EXPIRATION`, `initializeDefaultExpiration()` and
    `failUnreadableExpiration()`. `ServicesController::DEFAULT_EXPIRATION` is still there.

  ⚠️ Declare the fields of the creation in the `Arango::PAYLOAD` of the controller, `isPartOf` as an edge, as for
  `ServicesController`. Without this list, a controller writes the body of the request as it is.

- **A thumbnail no longer writes a reading in the journal of the shares** (2026-12-22) — a copy of an image counted as a
  reading when it was its largest copy. Two thumbnails were taken for one : the only copy of a catalogue of one size, and
  the first of several copies as large, since a copy never enlarges its image. A grid shown, nothing opened, wrote a line
  `fileRead` by image.
  - `mediaReadSize()` : the copy whose reading is a reading of the image — the largest one, the largest size declared when
    several are as large ; none in a catalogue of one size. `MediasController::content()` writes the line on it alone ;
    the original is read as before.
  - `mediaLargestSize()` is unchanged : it still tells the copy an archive or a share link sends.

- **The journal of the shares tells the bytes of the whole file, and a download is never answered `304`** (2026-12-22) —
  two faults of `MediaSharePublicController::content()` with `download=1` :
  - a piece from the first byte counts as a download, and the line told the bytes of that piece : `Range: bytes=0-4` on a
    file of 51370 bytes gave `"bytes" : 5`. The line now tells the whole after the slash of `Content-Range`
    (`bytes 0-4/51370`), or nothing when it is unknown ;
  - a visitor who already held the file in their cache was answered `304`, without a line in the journal nor a download
    counted, but on a link that caps its downloads. `CONDITIONAL_HEADERS`, new, `If-Modified-Since` and `If-None-Match`,
    are now taken off every download ; `Range` and `If-Range` are kept but on a capped link, so that a download cut on the
    way goes on. A file only seen keeps its cache.
  - the HTTP cache of Slim, after the controller, still compared the `ETag` with the request as it came, and answered
    `304` to a download the controller had sent and counted — on a capped link too, which lost a download without sending
    the file. A download asked with `If-None-Match` or `If-Modified-Since` now goes without its `ETag` ; one asked without
    them keeps it, for `If-Range`.
- **Who administers the closed folders no longer reads the names of what a closed folder holds in its journal**
  (2026-12-22) — `MediaShareEventsController` hid the name of the media, but named every folder and every link. Such a
  reader now reads the names of the closed folder and of the links made on it only, as `GET /medias/folders/closed` and
  the links of the folder give them ; a folder it holds, and a link made on such a folder before it was closed, hold their
  key alone.

- **`MediaShareEvents::forget()` erases the old addresses** (2026-12-22) — it read the lines with a projection named as a
  list (`[ '_key' ]`), which the collection refuses : the command `command:medias:shares:events:forget` ended on 1 and
  erased nothing. The projection names its field by its key (`[ '_key' => Filter::DEFAULT ]`) ; the journal in memory of
  the tests now refuses a projection named as a list, as the collection does.

- **The visitor of a share link is told the size of what is sent** (2026-12-22) — an image goes to the visitor as its
  largest copy, never as its original, but `contentSize` gave the size of the original : often several times more than what
  came. And the archive of a folder counted each image for one byte by pixel of its copy, far above the weight of the
  copy once compressed : a folder could be refused as too heavy while its archive weighed far less than the limit.
  - `MediaCopier::bytesOf()`, new : the bytes of a copy already made, in the first format of its catalogue — the one a
    reader who accepts it gets, and the one an archive holds. It makes nothing, and gives null for a copy not made yet.
  - `MediaSharePublicController` : the `contentSize` of an image that goes as a copy is the size of this copy once it is
    made, null before. Unchanged for a document, a drawing, and an image of a catalogue that makes no copies.
  - `MediaArchiver::measure()` : an image counts for its copy once it is made, for the estimate before. `bytes` stays the
    most the archive weighs, and is its weight when every copy is made.
- **A folder that moves carries the path of what it holds** (2026-12-20) — `MediaFolders::carry()` gave
  `updateMany()` a list of changes each with its `_key`, where it reads the changes by their key : the base answered
  « document not found » and the move of a folder that held something failed once the folder itself was written. The
  changes are now keyed by the key of their document. The models of the tests read them the same way, and fail on a key
  no document holds, as the base does.

- **A catalogue made public receives the capability that publishes, and nothing else** (2026-12-20) —
  `PATCH /medias/catalogues/{id}` with `public: true`, and `command:medias:catalogues change <key> --public true`,
  called `MediaCatalogueRights::grant()`, which gives the four capabilities of the catalogue to the roles of the rights
  each time : a capability taken from a role by hand came back, and every body that still said `public: true` on a
  catalogue public already gave them again. A new `MediaCatalogueRights::publish( Catalogue )` writes the permission
  that publishes when it is missing, and gives it to the roles of the rights that read the catalogue only — those an
  edge gives `catalogue.<key>` : a right that opens nothing is not given. No policy, and none of the three other
  capabilities. Both paths call it at the passage only, a catalogue not public before ; one public already keeps its
  rights as they are, and the command says so. `grant()` is unchanged : it gives the rights of a catalogue made, and
  writes them again through the action `grant`. The command traces `medias.catalogues.rights.publish` with the roles
  given.
- **A media of a catalogue no longer public is unpublished by who manages it** (2026-12-20) — unpublishing
  (`PATCH /medias/{id}`, `published: false`) asked for the capability that publishes whatever the catalogue ; a
  catalogue made not public holds none since `withdraw()`, so its media published could no longer be unpublished by
  anybody. In a catalogue that is not public, the capability that manages it is enough ; in a public one, unpublishing
  still asks for the capability that publishes, and publishing is unchanged.
- **`/access` no longer serves the capability that publishes of a catalogue that is not public** (2026-12-20) —
  `holders()` read the permission whatever the catalogue, where its PHPDoc promised `null` : a permission left from
  the time the catalogue was public was served with its holders, and came back to life with every one of them once the
  catalogue was made public again. It is `null` now, never read, and its holders are left out — a policy that held
  only it is no longer listed.
- **A media of a type the media library no longer takes does not move** (2026-12-19) — `MediaMover` checked the type
  of a media against its target catalogue only : a target that still named a type the list of the instance no longer
  holds let it in, where a file sent there was refused. `MediaMover` takes the `MediaTypes` as its last argument (every
  type of the repertoire when omitted) and refuses such a media as the way in does : `MediaRejection::TYPE_NOT_ALLOWED`,
  « The media library does not take the type … » ; nothing is written.

- **The day a media of the trash is purged no longer moves** (`MediasController::delete()`,
  `MediaCatalogueDestroyer::trash()`, `MediaPurger::expired()`) — it was reckoned at each reading from the days its
  catalogue keeps today : shortening them brought the purge of the media already in the trash forward, without a
  word. The day, `purgeDate`, is now written on the record when it goes to the trash, with the days of its catalogue
  at that moment ; restoring it clears the day. The purge takes the records whose day is past, in one query for every
  catalogue ; a record thrown away before the day was written is still taken as before, catalogue by catalogue.
- **`MediaCatalogueRights::grant()`** writes the capability that publishes for a public catalogue only : nothing is
  published in another one, and the right it gave opened nothing. A catalogue made public — by `PATCH
  /medias/catalogues/{id}` or `medias:catalogues change --public true` — is granted again, which writes the one
  missing. A catalogue made public no longer, or one that already held it, keeps it ; `revoke()` still removes all four.
- **`medias:catalogues grant`, `init`** — a catalogue whose capabilities were there named the four it could hold,
  `medias:publish.<key>` included on a catalogue that is not public, where no such right exists. They now name those it
  receives : `MediaCatalogueRights::given()`.
- **`MediaHistory`** — `lastMeasure()` and `lastAlert()` failed on every call : the condition on `object.@type`
  was written `doc.object.@type`, and AQL reads a bare `@type` as a bind parameter it was not given. The alerter, which
  never throws, read an empty journal : no return to normal was ever sent, a second refusal within the hour was
  emailed again, the trend always said « première mesure ». The attribute is now written between grave accents.
- **Comments that named a removed mechanism.** The integration tests of the users, the roles and the policies said
  their cascade was wired by `CASCADE_EDGES` on the controller, a mechanism the application no longer has : the edges
  declared under `AQL::EDGES` in the model definition connect their `OnDeleteVertex` listener to the `afterDelete`
  signal of the vertex. They now say so. In `AuthTestUsersCommand`, the docblock of `insertFakeSession()`, left above
  `expectedInvitationStatus()`, is back above its own method.

- **A user deleted from the console left its Casbin rows behind.** `auth:users:force-delete`, `auth:superadmin:delete`
  and the cleanup of `auth:test:users` delete the user through its model, and counted on its `afterDelete` signal to
  purge its `user_has_roles` / `user_has_permissions` edges and its `rbac` rows. The listeners of that signal are wired
  by the factories of services — the Casbin policy sync among them — that the HTTP entry point resolves at boot, and
  the console never : the `g` and `p` rows of the user stayed — `auth:policies:doctor --apply`, where it is scheduled,
  takes them out and raises an alert. The three commands take the new `eagers` init key (`EagerServicesTrait`) — the DI identifier of the list
  of those services, or the list itself — and resolve them just before the deletion, through `eagerLoad()`. Without
  the key, nothing changes, and the line of the deletion says the edges and the Casbin rows may stay. The cleanup of
  `auth:test:users` checks that the peer it drops leaves no edge and no `rbac` row ; its comment, and the docblocks of
  the two other commands, no longer promise a cascade the console did not run.

- **The fallback of a transparent image.** A reader who accepts no format of a catalogue that makes JPEG copies got the
  JPEG copy of a transparent image, its transparency lost : `MediaCopier` took any copy already made in a fallback
  format for the fallback itself. A copy already made now tells the fallback only in a format the catalogue does not
  make ; otherwise the image is read, and a transparent one gets its PNG.
- **The original of a media without copies.** An SVG or a file that is no image, in a catalogue that makes copies,
  asked for `FIELDS:content.original` to be read, and had no copy to be read in instead : no other reader could read it.
  Only the original of a media that has copies — an image of pixels (`mediaHasPixels()`) — is now kept behind the
  capability.
- **The date of a photo whose camera writes no offset.** Such a camera gives the hour of its clock only
  (`2026-07-14T16:45:12`), which a reader takes for an hour in UTC. The way in (`MediaRecorder`) now reads it in its
  timezone — a new argument `timezone` of its constructor, the one of PHP when null, refused when PHP does not know it —
  with the offset of that day : `2026-07-14T16:45:12+02:00` in `Europe/Paris`, `+01:00` in winter. A date that carries
  its offset is kept as it is. `mediaPhotoFields()` takes the timezone as a third argument, `Timezone::UTC` by default
  (`formatDateTime()` and `Timezone` of `oihana/php-core`, `bb592af` or later).

- `MediaDoctor` reads the fields of a record as the model expects them, each name with its filter
  (`Filter::DEFAULT`) : it gave a list of names, which the model wrote `0:doc.0, 1:doc.1…`, and every diagnosis ended
  on a syntax error of ArangoDB.

- `auth:zitadel:cleanup:orphan:roles` claims each ArangoDB role by its `identifier` and by its `name`, each one when it
  is not empty. A role whose `identifier` was an empty string claimed nothing — `''` is not `null`, so its `name` was
  never read — and `--force` deleted its Zitadel role.
- The account commands no longer announce a failure as a success. A deletion Zitadel refuses — `deleteUser()` or
  `deleteRole()` answering `null` — is counted as failed in the two orphan cleanups, and said in
  `auth:users:force-delete` and `auth:superadmin:delete`, which still delete the ArangoDB document. The two cleanups
  end in failure when a deletion failed. `auth:invitations:resync --force` counts a refused write and ends in failure :
  it calls the new `InvitationLifecycleTrait::writeUserInvitationStatus()`, which lets the failure through, where
  `setUserInvitationStatus()` keeps swallowing it for the controllers. `auth:superadmin:create` refuses before any
  write when the superadmin role or the `user_has_roles` model is missing, and ends in failure when the role could not
  be attached or the user could not be read back. The two deletions say when no Zitadel client is wired.
- A listing Zitadel refuses is no longer read as an empty one : `oihana/php-zitadel` now throws a
  `ZitadelRequestException`. `auth:zitadel:sync:oauth-clients` ends in failure before any write — it neither
  synchronizes nor deactivates —, and the two orphan cleanups end in failure without deleting anything.
- `auth:zitadel:cleanup:orphan:users` never deletes an administrator of Zitadel. A human user without an ArangoDB row
  whose username is its email was taken for an account the API created, and `--force` deleted it : the first
  administrator of a Zitadel instance has that very form. Each such candidate now has its administrator roles counted
  through `ZitadelClient::countAdministratorRoles()` — the roles the service account may not read included — and one
  who holds a role is listed under « Administrators kept », from the dry-run on, and never deleted. When Zitadel cannot
  tell whether a candidate administers something, the command ends in failure without deleting anything.

- Four small fixes. `ServicesPermissionsEffectiveController` answers `404` « Service not found » for an unknown
  service, where it answered `200` with no result. `MeActivitiesController` answers `404` « Activity not found » for the
  activity of another agent, the answer of an unknown one : its `403` told the caller that the id exists.
  `ServicesController::post()` no longer passes `policies` to the stored row — they are attached through edges, and a
  project without a payload whitelist wrote them on the service. `RolesController` logs the permissions it really
  copied to a new role, and apart those already there.

- `MeServicesController` answers `401` to a request without an authenticated caller, where it failed on a `TypeError` :
  `CurrentUserTrait::resolveUserKey()` takes `?string` and resolves `null` or `''` to no user. Its ownership check
  answers `400` « Missing service id » without an id — it answered `401` « User not found » — and writes every refusal
  on the response the route received.

- **A service is no longer created without expiration from a duration the server cannot add.** `PT1.5S` or
  `P99999999999999999999Y` matched the ISO 8601 syntax, then `resolveExpiresAt()` refused them and `ServicesController`
  dropped the field : `POST` created a service that never expires, `PATCH` answered `200` and changed nothing. Both
  guards ask `ExpirationResolverTrait::isResolvableExpiration()` and answer `400` `expiration_invalid`.

- **A password changed through a reset is answered as changed.** Once Zitadel has accepted the new password, a failed
  read of the reset row made `PasswordResetConfirmController::post()` answer `502` « Identity provider unreachable. »
  and audit `error` : the person was told the change failed. The read is logged as a warning, and the change answered
  `204` and audited `success`. A row that names no user no longer runs the revocation of the sessions under an empty
  key ; the webhook `user.human.password.changed` stays the safety net.

- **The current address cancels a pending change of e-mail.** `EmailChangeTrait::applyEmailChange()` answered
  `200` without doing anything when the address asked for was the current one, even while a change was pending : the
  identity provider kept the other address, and the confirmation link sent to it — a public route — stayed valid. A
  person who typed a wrong address, then sent their own back to keep it, left the owner of the wrong address able to
  take over the e-mail of the account. That request now cancels the pending change through `cancelEmailChange()`,
  as its documentation said : the identity provider is set back on the current address, which kills the code, and
  the `pendingEmail*` columns are cleared. The errors are those of the cancellation (`502`
  `zitadel_rollback_failed`, `503` `zitadel_not_configured`). Without a pending change, nothing changes.
- `UsersInviteController` : an invitation the collection does not store answers `500` « Failed to create the
  invitation », logged, before any code is asked of the identity provider. `createPendingInvitation()` returned
  `:object` while `insert()` may answer `null` : the `TypeError` became a `500` « Invitation workflow failed » whose
  log spoke of a type. The class documentation no longer says that the same token is reused after a mail that did
  not leave : every new try asks the identity provider for a fresh code, which replaces the stored one.
- **The media library : `uploadDate` is written as `created` and `modified`.** `MediaRecorder` wrote `uploadDate`,
  `created` and `modified` with `date( DATE_ATOM )`, in the local time of the server (`2026-12-01T10:00:00+01:00`) ;
  the model then set `created` and `modified` again, in UTC with milliseconds (`2026-12-01T09:00:00.000Z`) — a
  record carried two formats. `uploadDate` now comes from `now()` of `oihana/php-core`, in the format of the model,
  and the way in leaves `created` and `modified` to the model. The injected clock returns that string, no longer a
  timestamp.
- `LogsController` never sends the path of a log file or of the log folder to the client. `count()` and `lines()`
  answered a 500 carrying the message of the exception — the absolute path on the server ; the exception now goes
  up to the error handler, which logs it and hides a 5xx unless the error details are on. `lines()` answers 404
  for an unknown file, as `get()`, `put()` and `delete()` do. `put()` answered 404 for a file that exists but
  cannot be cleared : it now answers a 500 with a fixed message, and logs the path ; its `catch`, which nothing
  could reach, is gone. `LogsController` is fully covered.

### Changed

- The coverage no longer measures the live end-to-end test commands (`commands/tests/api`, `commands/tests/auth`,
  `TestSmtpCommand`) : they run by hand against a real API, Zitadel or SMTP server, and no unit test can reach them.
  Their network-free traits (`commands/tests/traits`) stay measured. The test of `AuthTestUserPasswordChangeCommand`
  declares `CoversNothing`, as its class is out of the scope. The coverage is now **44.9 % of the lines**
  (4,694 / 10,458), 33.0 % of the methods and 15.8 % of the classes — the starting point towards 100 %.
- Testing : the small folders are covered — `twig`, `helpers/payload`, `helpers/routing`, `helpers/http`, `config`,
  `auth/casbin`, `init`, `routing`, `mail`, `controllers/traits`, and the controllers at the root of `controllers`
  (API, version, info, login, callback, logout, logs, errors, addressed property). Tests that named a class without
  measuring it now say what they cover : the tests of `AuthSeedTrait` and `AnonymizeArangoDocumentsTrait` declare
  `CoversTrait`, the editing test of the configuration commands covers `AbstractConfigEditCommand`. A controller is
  built in a test through `ControllerContainer`, the smallest container it needs. The coverage is now **48.3 % of the
  lines** (5,048 / 10,458), 40.8 % of the methods and 30.3 % of the classes. Three branches stay uncovered there : the
  successful token exchange of `CallbackController` (its HTTP client cannot be given to it) and the `catch` of
  `LogsController::put()` (nothing it calls throws).

### Added

- **The media library : the folders** (`MediaFoldersController`, `MediaFolders`).
  - A folder belongs to one catalogue and follows its rights : `name`, `description`, `catalogue`, `isPartOf` (the
    key of its parent, null at the root of the catalogue), `author` (the `sub` of the account that made it),
    `created`, `modified`, `url` — the fields of `mediaFolderFields()`.
  - `MediaFoldersController` reads the folders under the rule of the catalogues — `doc.catalogue IN
    @mediaFoldersCatalogues` —, and writes them under the capability `PARAM:manage.<catalogue>` : `post()` makes a
    folder (`201`), `patch()` renames it, changes its description or moves it, `delete()` removes it (`204`). Its
    catalogue never changes, and its parent is a folder of the same catalogue — else `422` ; a folder never goes
    under itself or one of its descendants (`422`) ; two folders of the same parent never share a name, case and
    edge spaces ignored (`409`) ; only an empty folder goes — no folder and no media out of the trash in it (`409`).
    Its options : `CATALOGUES` and `FOLDERS`.
  - `MediaFolders` holds what the controllers ask of the tree : `find()`, `belongsTo()`, `isWithin()`, `nameTaken()`,
    `isEmpty()`.
  - `CatalogueRuleTrait::readManaged()` reads the document a caller asks to manage — under the rule of the
    catalogues, then the capability `PARAM:manage.<catalogue>`, else `403` — for the media and the folders alike.
  - A media lies in a folder of its catalogue, or at its root : `isPartOf`. `MediasController::post()` and `patch()`
    take it — a folder of another catalogue, or none, answers `422`, an empty text is the root ; `restore()` brings a
    media whose folder is gone back to the root. The tree is the option `MediasController::FOLDERS`.
  - `mediaFields()` returns `isPartOf` ; `mediaFolderCondition()` writes the condition of what a folder holds —
    `doc.isPartOf == @folder`, or `doc.isPartOf == null` for the root.
- **The media library : changing a record, the trash, the purge** (`MediasController`, `MediaPurger`,
  `MediasTrashPurgeCommand`).
  - `patch()` changes the properties of a record : `name`, `alternateName`, `description`, `caption`, `keywords`,
    `inLanguage`, and the rights of use `license`, `creditText`, `copyrightHolder`, `expires` — each a text or null,
    `expires` a date. Any other property answers `422` : what the way in read from the file is never written by hand.
    It asks for the capability `PARAM:manage.<catalogue>` (`mediaManageCapability()`), and the rights of use for
    `FIELDS:rights.update` too (`MediaCapability::RIGHTS_UPDATE`) — else `403`.
  - `delete()` no longer removes a record : it puts it in the trash, with `trashed` (the date) and `trashedBy` (the
    `sub` of the caller) ; its file stays. A media in the trash is out of every reading — the rule of the catalogues
    adds `doc.trashed == null` (`mediaTrashCondition()`) —, so its record, its content and its changes answer `404`.
    `trash()` lists the trash — each media with `purgeDate`, the day it will be purged (`mediaPurgeDate()`) —,
    `restore()` takes a media out of it, `purge()` removes it for good — all three under the same capability. The methods are named `MediasController::TRASH`, `RESTORE`, `PURGE` ; the way out is the
    option `MediasController::PURGER`.
  - `MediaPurger` removes a record, then its file when no record — in the trash or not — of the same storage holds the
    same hash any more ; and lists the records thrown away for longer than their catalogue keeps them.
  - A catalogue says how long its trash keeps a media : `trashDays`, **30** by default (`Catalogue::TRASH_DAYS`), at
    least one day.
  - `command:medias:trash:purge` purges the expired media : a dry run by default, `--yes` to remove, `--limit` to cap
    the records read in each catalogue ; a record that fails is reported and the command ends on a failure.
  - The way in (`MediaRecorder`) no longer takes a record in the trash for a duplicate : a file sent again after it was
    thrown away gets a new record, with the rules `reuse` and `refuse` alike.
  - `mediaFields()` returns `trashed` and `trashedBy`.
- **The record of a media gives the address of its file.** `mediaFields()` computes `contentUrl` when the media is
  read, for a file the API keeps (`nature` = `hosted`) : its `url` followed by `MediaPath::CONTENT` (`/content`), the
  route of `MediasController::content()` — never stored. A remote media keeps the address it stores. Built by the
  model, in a list as in a record, with `Field::SUFFIX` of `oihana/php-arango` (`81a2a83` or later). The new class
  `oihana\api\medias\enums\MediaPath` holds the ends of the addresses of a media.
- `MediasController::CONTENT`, the name of the method that returns the file of a media : a route names it instead of
  writing `'content'`.
- **The media library : sending a file, reading its content** (`MediasController`). `post()` receives a
  `multipart/form-data` form : the key of the catalogue under `catalogue`, the file under `file`, and only the
  properties of `MediaUploadField::RECORD_FIELDS` (`name`, `alternateName`, `description`, `caption`, `keywords`,
  `inLanguage`), as text — anything else answers `422`. Sending needs the capability of the catalogue,
  `PARAM:upload.<key>` (`mediaUploadCapability()`, `MediaCapability::UPLOAD`), beside the permission of the route :
  reading a catalogue is not sending into it, and a catalogue that does not exist answers the same `403`. A file
  larger than what PHP takes answers `413`, no file `422`. The file is moved to a temporary file, given to
  `MediaRecorder` as `uploaded`, and the temporary file is removed whatever happens. A refusal answers with its status
  (`REJECTION_STATUS` : `tooLarge` `413`, `typeNotAllowed` `415`, `duplicate` `409`, the others `422`) and its reason
  under `reason`. The answer is the record, `201` — `200` with the rule `reuse`. `content()` returns the file of a
  media under the rule of reading : a media that does not exist, of a catalogue the caller cannot read, or whose file
  the API does not keep answers `404`. Its `ETag` is its SHA-256 hash (`304` on `If-None-Match`) ; the file is sent by
  `RangeTrait::rangeFileResponse()` of `oihana/php-controllers` — `206` for a `Range`, streamed — with the recorded
  type, `Cache-Control: private, no-cache` (so `ConditionalRequest` never reads the file to hash it) and a
  `Content-Disposition` named after the record (`mediaContentDisposition()` : `inline` for an image, a sound, a video
  or a PDF, `attachment` otherwise ; `filename` in ASCII and `filename*` in UTF-8, with the extension of the type). A
  file missing in its storage answers `500`, logged without its path. The controller takes two options, `recorder`
  and `storages` (an instance or a service of the container) ; without them, sending or reading a content throws a
  `LogicException`. Needs `oihana/php-controllers` from `5d90d5e` (`FileResponseOption::CONTENT_TYPE`).
- **The media library : `additionalType` told by the content.** `MediaRecorder` writes the schema.org type of a media
  from the type read in its content (`mediaAdditionalType()` : `ImageObject`, `VideoObject`, `AudioObject`, or
  `MediaObject`), never from its name nor from the client ; `additionalType` joins `COMPUTED`. `record()` takes a
  by-reference `reused`, set to `true` when the rule `reuse` returns the record that already held the file.
  `Catalogue` gains `AUDIO_FAMILY` and `VIDEO_FAMILY`, beside `IMAGE_FAMILY`.
- **The media library : the only way in of a file, and its storage** (`oihana\api\medias`). `MediaRecorder::record()`
  is the one path by which a hosted media enters — sent, made by the API or fetched from another source, its
  `provenance` (`MediaProvenance` : `uploaded`, `generated`, `harvested`). It checks, in order, the catalogue, the
  weight (before reading the file), the type read in the content (`matchesMimeType()` of `oihana/php-files` : `image/*`
  never takes SVG), the dimensions of an image read without decoding it and its number of pixels ; then computes the
  SHA-256 hash, stores the file by its hash in the storage of the catalogue, and writes the record (`catalogue`,
  `nature`, `provenance`, `encodingFormat`, `contentSize`, `sha256`, `width`, `height`, `uploadDate`, `source`, and the
  key of its `storage`, never returned). The file first, the record after : a stored file without a record is harmless,
  the opposite would be a loss. A refusal is a `MediaRejectedException` carrying its reason (`MediaRejection`) — nothing
  stored, no record written ; the fields given cannot write what is measured. `Storages` reads `[[medias.storages]]`
  (a `disk` driver and its `root`, which must exist) and gives each catalogue its storage. A catalogue gains three keys :
  `maxPixels` (required when it takes images), `duplicates` (`MediaDuplicates` : `allow` — one more record, the file
  stored once —, `reuse` — the record that holds the file —, `refuse`) and `storage` (the only one when absent).
  `mediaFields()` returns `provenance`. `ext-imagick` is suggested, and required by the tests.
- **The media library : catalogues, the record of a media, the rule of reading** (`oihana\api\medias`). A media
  belongs to one catalogue, and the catalogue holds its rules and decides who reads it. `Catalogue` and `Catalogues`
  read the `[medias]` section of the configuration once : a catalogue has a `key`, a `name`, the `mimeTypes` it takes
  (`image/*` for every image), a `maxBytes`, and a `public` rule, `false` by default ; a block that cannot be read —
  a missing or malformed key, a key declared twice, an empty list of types, a key the catalogue does not know — is
  refused whole, with the name of the catalogue. `MediasController` (a documents controller) adds
  `doc.catalogue IN @mediasCatalogues` to every query of its model — a list, a count, the reading of one media —, with
  the catalogues whose capability the caller holds, `PARAM:catalogue.<key>` on the object of the controller
  (`mediaCatalogueCapability()`). The rule is closed by default : no user, no enforcer or no capability reads
  nothing, a media of a catalogue the caller cannot read answers as a media that does not exist, a media whose
  catalogue is no longer declared is read by nobody, and a filter of the client only narrows the list.
  `mediaFields()` gives the fields of a media — schema.org `MediaObject`, plus `catalogue`, `nature` (`MediaNature` :
  hosted, remote, embedded) and `source`, the identity of the file at the service it came from (`MediaSource` :
  `name`, `identifier`, `dateModified`, `checksum`) —, which an API spreads into its model. Nothing receives a file
  yet.

- A ceiling of the request body per route : `MaxBodySize` and `MultipartBodyParsing` take a `routes` list, each
  route giving a path and its own `maxBytes`. A route covers its path and every path under it (`/uploads` covers
  `/uploads/42`, never `/uploadsX`), the most precise one wins, and a path no route covers keeps the general
  ceiling. A route badly written is ignored, so a mistake can never open a path wider than intended. Without
  `routes`, both middlewares behave as before. The rule lives in `maxBodyBytesFor()` (`oihana\api\helpers\http`).
- The foundation of a PHP REST API, extracted from an application where it was born : application bootstrap,
  middlewares, Zitadel authentication (PKCE and machine-to-machine), Casbin authorization, sessions, audit,
  configuration, mail, and the console commands that administer them.
- `oihana/php-m2m` is optional : only the three console commands that test the machine-to-machine access from
  the client side need it.
- A continuous integration on GitHub Actions : every push to `main` and every pull request validates `composer.json`
  and runs the test suite on PHP 8.4.
- `composer coverage` and `composer coverage:md`, which write the coverage report to `build/coverage/` (not committed).
  The suite counts 1,456 tests ; the coverage is **26.8 % of the lines** (4,689 / 17,503), 23.4 % of the methods and
  13.3 % of the classes. The end-to-end console commands (`commands/tests/**`), which run against a live API, make 41 %
  of the lines and are almost uncovered.
- Testing : the five tests of a trait name it with `CoversTrait` — `CoversClass` on a trait is refused by PHPUnit 13
  when the coverage is measured, and the run failed.
