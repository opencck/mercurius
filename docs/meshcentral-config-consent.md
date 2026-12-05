---
title: "MeshCentral — configuration schema: user consent, notification, privacy bar, agent enrolment"
source: https://raw.githubusercontent.com/Ylianst/MeshCentral/master/meshcentral-config-schema.json
fetched: 2026-12-05
---

> Источник: <https://raw.githubusercontent.com/Ylianst/MeshCentral/master/meshcentral-config-schema.json>

# MeshCentral configuration schema — consent, notification, privacy bar and agent enrolment keys

Excerpt of `meshcentral-config-schema.json` (branch `master`, Apache-2.0). Only the keys listed below were copied; each block is the schema node as it stands in the file.

## Domain keys (`domains.<name>`)

### `domains.<name>.userConsentFlags`

```json
{
  "userConsentFlags": {
    "type": "object",
    "description": "Use this section to require user consent for this domain.",
    "properties": {
      "desktopnotify": {
        "type": "boolean",
        "default": false,
        "description": "Enable desktop notification for this domain."
      },
      "terminalnotify": {
        "type": "boolean",
        "default": false,
        "description": "Enable terminal notification for this domain."
      },
      "filenotify": {
        "type": "boolean",
        "default": false,
        "description": "Enable files notification for this domain."
      },
      "desktopprompt": {
        "type": "boolean",
        "default": false,
        "description": "Enable desktop prompt for this domain."
      },
      "terminalprompt": {
        "type": "boolean",
        "default": false,
        "description": "Enable terminal user prompt for this domain."
      },
      "fileprompt": {
        "type": "boolean",
        "default": false,
        "description": "Enable files prompt for this domain."
      },
      "desktopprivacybar": {
        "type": "boolean",
        "default": false,
        "description": "Enable remote desktop privacy bar for this domain."
      }
    }
  }
}
```

### `domains.<name>.consentMessages`

```json
{
  "consentMessages": {
    "type": "object",
    "description": "This section is used to customize user consent prompts, these show up when asking if a remote session is allowed or not.",
    "properties": {
      "Title": {
        "type": "string",
        "description": "Title of the consent message."
      },
      "Desktop": {
        "type": "string",
        "description": "Consent message that is shown when a remote desktop session is connected, you can use {0} to represent the realname and {1} to represent the username."
      },
      "Terminal": {
        "type": "string",
        "description": "Consent message that is shown when a remote terminal session is connected, you can use {0} to represent the realname and {1} to represent the username."
      },
      "Files": {
        "type": "string",
        "description": "Consent message that is shown when a remote file session is connected, you can use {0} to represent the realname and {1} to represent the username."
      },
      "consentTimeout": {
        "type": "integer",
        "default": 30,
        "description": "How long in seconds to show the user consent dialog box."
      },
      "autoAcceptOnTimeout": {
        "type": "boolean",
        "default": false,
        "description": "If true, user consent is accepted after the timeout."
      },
      "autoAcceptIfNoUser": {
        "type": "boolean",
        "default": false,
        "description": "If true, user consents for desktop, terminal, and file are accepted if no user is logged in."
      },
      "autoAcceptIfDesktopNoUser": {
        "type": "boolean",
        "default": false,
        "description": "If true, user consent for desktop access is accepted if no user is logged in."
      },
      "autoAcceptIfTerminalNoUser": {
        "type": "boolean",
        "default": false,
        "description": "If true, user consent for terminal access is accepted if no user is logged in."
      },
      "autoAcceptIfFileNoUser": {
        "type": "boolean",
        "default": false,
        "description": "If true, user consent for file access is accepted if no user is logged in."
      },
      "autoAcceptIfLocked": {
        "type": "boolean",
        "default": false,
        "description": "If true, user consents for desktop, terminal, and file are accepted if device is locked."
      },
      "autoAcceptIfDesktopLocked": {
        "type": "boolean",
        "default": false,
        "description": "If true, user consent for desktop access is accepted if device is locked."
      },
      "autoAcceptIfTerminalLocked": {
        "type": "boolean",
        "default": false,
        "description": "If true, user consent for terminal access is accepted if device is locked."
      },
      "autoAcceptIfFileLocked": {
        "type": "boolean",
        "default": false,
        "description": "If true, user consent for file access is accepted if device is locked."
      },
      "oldStyle": {
        "type": "boolean",
        "default": false,
        "description": "If true, user consent will be shown in an old style prompt box rather than the new style consent-box."
      }
    }
  }
}
```

### `domains.<name>.notificationMessages`

```json
{
  "notificationMessages": {
    "type": "object",
    "description": "This section is user to customize user notifications when a remote desktop, terminal or file session is connected to a remote system.",
    "properties": {
      "Title": {
        "type": "string",
        "description": "Title of the notification message."
      },
      "Desktop": {
        "type": "string",
        "description": "Message to show when a remote desktop session is connected, you can use {0} to represent the realname and {1} to represent the username."
      },
      "Terminal": {
        "type": "string",
        "description": "Message to show when a remote terminal session is connected, you can use {0} to represent the realname and {1} to represent the username."
      },
      "Files": {
        "type": "string",
        "description": "Message to show when a remote file session is connected, you can use {0} to represent the realname and {1} to represent the username."
      }
    }
  }
}
```

### `domains.<name>.desktopPrivacyBarText`

```json
{
  "desktopPrivacyBarText": {
    "type": "string",
    "description": "This is the text that will be shown in the remote desktop privacy bar. You can use {0} to display the account realname or {1} to display the account identifier in the string."
  }
}
```

### `domains.<name>.desktopPrivacyBarMaxWidth`

```json
{
  "desktopPrivacyBarMaxWidth": {
    "type": "integer",
    "minimum": 1,
    "description": "Maximum width of the remote desktop privacy bar in pixels. When not set, the agent determines the width."
  }
}
```

### `domains.<name>.agentInviteCodes`

```json
{
  "agentInviteCodes": {
    "type": "boolean",
    "default": false,
    "description": "Enabled a feature where you can set one or more invitation codes in a device group. You can then give a invitation link to users who can use it to download the agent."
  }
}
```

### `domains.<name>.lockAgentDownload`

```json
{
  "lockAgentDownload": {
    "type": "boolean",
    "default": false,
    "description": "When enabled, MeshCentral will block all downloads of MeshAgent including install scripts, if the user is not logged in"
  }
}
```

### `domains.<name>.agentSelfGuestSharing`

```json
{
  "agentSelfGuestSharing": {
    "type": [
      "boolean",
      "object"
    ],
    "default": false,
    "description": "When set to true, MeshCentral Assistant can create it's own guest sharing links.",
    "properties": {
      "expire": {
        "type": "number",
        "description": "When set, limits the self-created guest sharing link to this number of minutes."
      }
    }
  }
}
```

### `domains.<name>.agentAllowedIP`

```json
{
  "agentAllowedIP": {
    "type": [
      "string",
      "array"
    ],
    "default": null,
    "description": "When set, only agents from allowed IP address ranges can connect to the server. Example: \"192.168.2.100,192.168.1.0/24\" \"file:agentAllowedIP.txt\""
  }
}
```

### `domains.<name>.agentAllowedIPNewAgents`

```json
{
  "agentAllowedIPNewAgents": {
    "type": [
      "string",
      "array"
    ],
    "default": null,
    "description": "When set, only new agents from allowed IP address ranges can enroll in this domain. Existing agents can reconnect from other addresses unless agentAllowedIP or agentBlockedIP restricts them. Example: \"192.168.2.100,192.168.1.0/24\" \"file:agentAllowedIPNewAgents.txt\""
  }
}
```

### `domains.<name>.agentBlockedIP`

```json
{
  "agentBlockedIP": {
    "type": [
      "string",
      "array"
    ],
    "default": null,
    "description": "When set, agents from these denied IP address ranges will not be able to connect to the server. Example: \"192.168.2.100,192.168.1.0/24\" \"file:agentBlockedIP.txt\""
  }
}
```

### `domains.<name>.guestDeviceSharing`

```json
{
  "guestDeviceSharing": {
    "type": [
      "boolean",
      "object"
    ],
    "default": true,
    "description": "When set to false, the desktop/terminal sharing link feature is not available.",
    "properties": {
      "maxSessionTime": {
        "type": "number",
        "description": "When set, limits the maximum length of a guest session, in minutes."
      }
    }
  }
}
```

### `domains.<name>.assistantTypeAgentInvite`

```json
{
  "assistantTypeAgentInvite": {
    "type": "integer",
    "default": 0,
    "description": "0 = System Tray, Connect on user request, 1 = System Tray, Always Connected, 2 = Application, Connect on user request, 3 = Application, Always connected, 4 = System Tray, Monitor Only"
  }
}
```

### `domains.<name>.agentNoProxy`

```json
{
  "agentNoProxy": {
    "type": "boolean",
    "default": false,
    "description": "When enabled, all newly installed MeshAgents will be instructed to no use a HTTP/HTTPS proxy even if one is configured on the remote system"
  }
}
```

### `domains.<name>.agentConfig`

```json
{
  "agentConfig": {
    "type": "array",
    "uniqueItems": true,
    "items": {
      "type": "string"
    },
    "default": null,
    "description": "Key and values to add to the MeshAgent .msh file"
  }
}
```

## Server keys (`settings`)

### `settings.lockAgentDownload`

```json
{
  "lockAgentDownload": {
    "type": "boolean",
    "default": false,
    "description": "When enabled, MeshCentral will block all downloads of MeshAgent including install scripts, if the user is not logged in"
  }
}
```

### `settings.agentAllowedIP`

```json
{
  "agentAllowedIP": {
    "type": [
      "string",
      "array"
    ],
    "default": null,
    "description": "When set, only agents from allowed IP address ranges can connect to the server. Example: \"192.168.2.100,192.168.1.0/24\" \"file:agentAllowedIP.txt\""
  }
}
```

### `settings.agentAllowedIPNewAgents`

```json
{
  "agentAllowedIPNewAgents": {
    "type": [
      "string",
      "array"
    ],
    "default": null,
    "description": "When set, only new agents from allowed IP address ranges can enroll. Existing agents can reconnect from other addresses unless agentAllowedIP or agentBlockedIP restricts them. Example: \"192.168.2.100,192.168.1.0/24\" \"file:agentAllowedIPNewAgents.txt\""
  }
}
```

### `settings.agentBlockedIP`

```json
{
  "agentBlockedIP": {
    "type": [
      "string",
      "array"
    ],
    "default": null,
    "description": "When set, agents from these denied IP address ranges will not be able to connect to the server. Example: \"192.168.2.100,192.168.1.0/24\" \"file:agentBlockedIP.txt\""
  }
}
```

### `settings.agentPing`

```json
{
  "agentPing": {
    "type": "integer",
    "minimum": 1,
    "description": "When specified, sends data to the agent at x seconds interval and expects a response from the agent."
  }
}
```

### `settings.agentPong`

```json
{
  "agentPong": {
    "type": "integer",
    "minimum": 1,
    "description": "When specified, sends data to the agent at x seconds interval."
  }
}
```

### `settings.agentIdleTimeout`

```json
{
  "agentIdleTimeout": {
    "type": "integer",
    "minimum": 1,
    "default": 150,
    "description": "How much time in seconds with no traffic from an agent before dropping the agent connection."
  }
}
```

### `settings.agentsInRam`

```json
{
  "agentsInRam": {
    "type": "boolean",
    "default": false,
    "description": "Loads all agent binaries in RAM for faster agent updates."
  }
}
```

### `settings.agentLogDump`

```json
{
  "agentLogDump": {
    "type": "boolean",
    "default": false,
    "description": "Automatically downloads all agent error logs into meshcentral-data/agenterrorlogs.txt."
  }
}
```

### `settings.agentCoreDump`

```json
{
  "agentCoreDump": {
    "type": "boolean",
    "default": false,
    "description": "Automatically activates and transfers any agent crash dump files to the server in meshcentral-data/coredumps."
  }
}
```

### `settings.agentSignLock`

```json
{
  "agentSignLock": {
    "type": "boolean",
    "default": false,
    "description": "When code signing an agent using authenticode, lock the agent to only allow connection to this server. (This is in testing, the default value will change to true in the future)."
  }
}
```

### `settings.agentTimeStampServer`

```json
{
  "agentTimeStampServer": {
    "type": [
      "boolean",
      "string"
    ],
    "default": "http://timestamp.sectigo.com",
    "description": "The time stamping server to use when code signing Windows executables. When set to false, the executables are not time stamped."
  }
}
```

### `settings.allowHighQualityDesktop`

```json
{
  "allowHighQualityDesktop": {
    "type": "boolean",
    "default": true,
    "description": "When false, users will only be able to set remote desktop image quality to 60%, this can reduce server bandwidth usage."
  }
}
```

### `settings.desktopMultiplex`

```json
{
  "desktopMultiplex": {
    "type": "boolean",
    "default": false,
    "description": "When true, enabled a server modules that efficiently splits a remote desktop stream to multiple browsers. Also allows slow browsers to not slow down the session for fast ones, this comes at the cost of extra server memory and processing for all remote desktop sessions."
  }
}
```

### `settings.userAllowedIP`

```json
{
  "userAllowedIP": {
    "type": [
      "string",
      "array"
    ],
    "default": null,
    "description": "When set, only users from allowed IP address ranges can connect to the server. Example: \"192.168.2.100,192.168.1.0/24\" \"file:userAllowedIP.txt\""
  }
}
```

### `settings.agentWsCompression`

```json
{
  "agentWsCompression": {
    "type": "boolean",
    "default": false,
    "description": "Enables agent-side, websocket per-message deflate compression. wscompression must also be true for this to work."
  }
}
```
