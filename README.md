# 20i Server Module for PNLCS

20i reseller hosting: provisioning, suspend/unsuspend, package changes, usage and StackCP single sign-on.

## Features

- **Provisioning (`create`)**: Looks up an existing 20i Stack User by client email (or creates one with the client's contact details) and creates the hosting package via `/reseller/*/addWeb`, storing `twentyi_package_id` and `twentyi_stack_user` in service module data.
- **Suspend & Unsuspend (`suspend` / `unsuspend`)**: Toggles the package's `default` subservice state via `/package/{id}/userStatus` and updates service status and suspension metadata in PNLCS.
- **Termination (`terminate`)**: Deletes the package via `/reseller/*/updatePackage` (`delete-id`) and marks the service as `terminated`.
- **Package Changes (`changePackage`)**: Changes the package bundle type on the same platform via `/reseller/*/updatePackage` (`packageBundleTypes`).
- **Usage & Quotas (`usageUpdate` & `liveUsage`)**: Syncs disk and bandwidth usage and limits (treating unlimited/`INF` quotas as `0`) in bulk for active services on the server or on-demand for a single service.
- **StackCP Single Sign-On (`ssoLogin`)**: Authenticates with `auth-api.20i.com:3000/login/authenticate`, creates a branded session on StackCP, and returns a one-time `login/sso` URL (honoring white-label `brandDomain` and `brandSubdomain` when configured).
- **Package Listing (`listPackages`)**: Lists available hosting package types from `/reseller/*/packageTypes` while excluding virtual (`platform === "virtual"`) packages.

## Installation

Place the module files in `modules/Servers/TwentyI/`:
   
   modules/
   └── Servers/
       └── TwentyI/
           ├── TwentyIModule.php
           ├── pnlcs.json
           └── README.md

## Server Configuration

In 20i Reseller API, copy your combined API key in the format generalKey+oauthKey.

In PNLCS, go to Setup → Servers and create a server using module twentyi:

API Token / Access Hash (or Password): Enter generalKey+oauthKey.

Username: Leave blank (unused).

Run Test Connection to confirm access to /reseller/*/packageTypes.

Note: Both parts of generalKey+oauthKey are needed for StackCP SSO (ssoLogin). The general/services key is used for API provisioning, package listing, and usage checks.

## Product Configuration

Assign your 20i server to the product in PNLCS.

Select a package type from the package list (saved under package_name, twentyi_type, or type_code).

Optionally configure twentyi_location in the product's config_options:

dc_location-lhr (UK)
dc_location-dfw (USA)
dc_location-sin (Singapore)

## Operational Notes

Imported Services: If twentyi_package_id is not yet stored on a service with a domain, the module queries /package/{domain} and saves the resolved ID.
