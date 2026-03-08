# Customization

> **Customize the package's providers for your specific needs**

This section covers how to customize the package's providers.

## 📋 Overview

The package uses two providers that can be customized, plus an extra data provider for attaching contextual data:

| Provider              | Purpose                                  | Default                                   |
|-----------------------|------------------------------------------|-------------------------------------------|
| User Provider         | Returns current user information         | `DH\AuditorLaravel\User\UserProvider`     |
| Role Checker          | Checks if user can view entity audits    | `DH\AuditorLaravel\Security\RoleChecker`  |
| Extra Data Provider   | Injects contextual data into audit entries | `null` (disabled)                       |

```mermaid
flowchart LR
    subgraph PROVIDERS["Customizable Providers"]
        direction TB
        UP["👤 UserProvider<br>Who made the change?"]
        RC["🛡️ RoleChecker<br>Who can view audits?"]
        ED["📦 ExtraDataProvider<br>Additional context"]
    end

    UP --> AUDIT["Audit Entry"]
    RC --> VIEWER["Audit Viewer"]
    ED --> AUDIT
```

## 📦 Built-in Providers

### UserProvider

The default `UserProvider`:

- ✅ Gets the current user from `Auth::user()`
- ✅ Extracts user ID via `getAuthIdentifier()`
- ✅ Prefers `email` attribute for the username, falls back to identifier

### RoleChecker

The default `RoleChecker`:

- ✅ Uses Laravel's `Gate::allows()`
- ✅ Checks Gate abilities configured per entity
- ✅ Grants access if no abilities configured
- ✅ Grants access if no user is authenticated

## 🤔 When to Customize

### User Provider

- ❌ You don't use Laravel's built-in authentication
- 🔧 You need additional user information in audit entries
- 🔐 You have a custom authentication system (API tokens, OAuth, SSO)

### Role Checker

- 🔄 You need complex authorization logic beyond `Gate::allows()`
- 🔗 You integrate with an external authorization service
- 🎯 You need entity-specific or context-aware access control

### Extra Data Provider

- 📋 You want to attach request context to every audit entry (route, request ID, tenant)
- 🔍 You need to filter audit entries by custom context later

---

## 📚 Customization Guides

- 👤 [User Provider](user-provider.md) - Custom user identification
- 🛡️ [Role Checker](role-checker.md) - Custom access control
- 📦 [Extra Data](extra-data.md) - Attach additional data to audit entries
