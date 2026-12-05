---
title: "Teleport — Join Methods and Tokens"
source: https://goteleport.com/docs/reference/deployment/join-methods/
fetched: 2026-12-05
---

> Источник: <https://goteleport.com/docs/reference/deployment/join-methods/>

# Join Methods and Tokens

This guide explains the core concepts behind the Teleport joining process, references all supported join methods and classifies them based on their security properties. This guide does not explain step-by-step how to join an instance with each join method, but links to the relevant How-To guides when possible.

---

PREREQUISITE

You must be familiar with the [Teleport Core concepts](https://goteleport.com/docs/core-concepts.md) before reading this page.

---

## Definitions

### Joining

Joining a Teleport cluster is the act of establishing trust between a new Teleport instance and all the existing instances already part of the Teleport cluster. At the end of the joining process, the Auth Service signs certificates for the joining instance. Those certificates represent the trust that was established. With them, the newly-joined instance can interact with the other Teleport instances.

To request its certificates, an instance must prove its identity to the Auth Service. Teleport offers multiple ways for a joining instance to prove its authenticity, they are called the join methods.

The joining process only happens when a Teleport service doesn't have valid certificates. Once the token is exchanged for certificates, those certificates are used on all subsequent attempts to connect. In most cases, this happens during the first startup.

### Join methods

A join method is a way for the Auth Service to validate that an instance requesting to join the Teleport cluster is legitimate. Some join methods are universal while others rely on the joining instance context. For example cloud-provider join-methods (such as `iam`, `gcp` or `azure`) or CI-provider (such as `github`, `gitlab`, `circleci`) are more flexible and provide better security guarantees but require the joining instance to run in a specific cloud-provider.

Different join methods may provide different security guarantees. e.g. some join methods allow the joining instance to request renewable certificates while other will require the instance to join again to renew its certificate.

The join method and its parameters are specified in the token resource.

### Token

A Token is a Teleport resource that specifies which join method can be used in which context. For example, a token can allow SSH services to join with the `iam` join method if they are in the AWS account `333333333333` and can assume the role `teleport-instance-role`:

```
kind: token
version: v2
metadata:
  name: my-iam-token
spec:
  roles: [Node]
  join_method: iam
  allow:
  - aws_account: "333333333333"
    aws_arn: "arn:aws:sts::333333333333:assumed-role/teleport-instance-role/i-*"

```

---

IMPORTANT

The token name may, or may not be sensitive depending on the join method. Secret-based join methods rely on the token name to be secret. In such cases the token name must be protected as knowing the token name in enough for an instance to join the cluster.

---

## Classification of join methods

### Secret vs delegated

#### Secret-based join methods

Secret-based join methods are universal: Teleport service can use a secret-based join method regardless of the platform/cloud provider it runs on. The joining instance sends the secret and the Auth Service validates that it matches the one it knows. Those joining methods are inherently prone to secret exfiltration and the delegated join methods should be preferred when available. If you have to use a secret-based join method, it is recommended to use short-lived tokens (valid only 1 hour for example) to reduce the risk of the token leaking.

Secret-based join methods are:

- [ephemeral `token`](#ephemeral-tokens)
- [static `token`](#static-tokens)

---

WARNING

Teleport supports static tokens for backward compatibility, their use should be avoided.

---

#### Delegated join methods

Delegated join methods rely on the context of the joining instance and a third party to establish trust. The third party can be a cloud provider, a CI platform or the container runtime. Those methods cannot be used for every instance (e.g. joining an SSH agent from a Raspberry Pi is not possible) but should be preferred when possible.

Delegated join methods might also offer more granularity. For example, cloud-provider based join methods can allow instances to join based on their Availability Zone, service account, or cloud account ID.

Delegated join methods are:

- [`azure`](#azure-managed-identity-azure)
- [`azure_devops`](#azure-devops-azure_devops)
- [`bitbucket`](#bitbucket-pipelines-bitbucket)
- [`bound_keypair`](#bound-keypair-bound_keypair)
- [`circleci`](#circleci-circleci)
- [`ec2`](#aws-ec2-identity-document-ec2)
- [`env0`](#env0-env0)
- [`gcp`](#gcp-service-account-gcp)
- [`generic_oidc`](#generic-oidc-generic_oidc)
- [`github`](#github-actions-github)
- [`gitlab`](#gitlab-gitlab)
- [`iam`](#aws-iam-role-iam)
- [`kubernetes`](#kubernetes-kubernetes)
- [`oracle`](#oracle-cloud-oracle)
- [`spacelift`](#spacelift-spacelift)
- [`terraform_cloud`](#terraform-cloud-terraform_cloud)
- [`tpm`](#trusted-platform-module-tpm)

### Renewable vs non-renewable

Depending on the join method used, the Auth Service might issue renewable or non-renewable certificates.

When the certificate is about to expire, instances with renewable certificates can request a new one without having to use a token again. Typically, secret-based join methods provide renewable certificates because the secret token is sensitive and typically short-lived. With a single join, the instance can stay part of the cluster indefinitely.

Renewable join-methods are:

- [ephemeral `token`](#ephemeral-tokens)
- [static `token`](#static-tokens)
- [`ec2`](#aws-ec2-identity-document-ec2)
- [`bound_keypair`](#bound-keypair-bound_keypair)

Nodes with non-renewable certificates must join again in order to get a new certificate before expiry. The instance will have to prove again that it is legitimate. The non-renewable join methods guarantee that an attacker stealing the instance certificates will not be able to maintain access to the Teleport cluster. Those join methods can be considered more secure and more appropriate for temporary workloads such as CI/CD pipelines or containerized environments.

Non-renewable join methods are:

- [`iam`](#aws-iam-role-iam)
- [`azure`](#azure-managed-identity-azure)
- [`azure_devops`](#azure-devops-azure_devops)
- [`env0`](#env0-env0)
- [`gcp`](#gcp-service-account-gcp)
- [`generic_oidc`](#generic-oidc-generic_oidc)
- [`github`](#github-actions-github)
- [`circleci`](#circleci-circleci)
- [`gitlab`](#gitlab-gitlab)
- [`kubernetes`](#kubernetes-kubernetes)
- [`tpm`](#trusted-platform-module-tpm)

## Token resource reference

The token resource has the following common fields for all join methods:

```
# token.yaml
kind: token
version: v2
metadata:
  name: my-token-name
spec:
  # System roles describe what services the joining Teleport instance can run.
  # Those roles are written on the instance certificate. If you want to change
  # them (e.g. add Application access to an SSH Node), you need to:
  # - edit the token to update the roles (e.g. add "App")
  # - un-register the Teleport instance
  # - modify its configuration to enable the new service (here "app_service.enabled")
  # - have the instance join again
  #
  # You should use the minimal set of system roles required.
  # Common roles are:
  # - "Node" for SSH Service
  # - "Proxy" for Proxy Service
  # - "Kube" for Kubernetes Service
  # - "App" for Application Service
  # - "Db" for Database Service
  # - "WindowsDesktop" for Windows Desktop Service
  # - "Discovery" for Discovery Service
  # - "Bot" for Machine & Workload Identity (when set, "spec.bot_name" must be set in the token)
  # - "MDM" for Jamf Service
  roles:
    - Node
    - App
  join_method: gcp
  # Only set bot name when the token is used for Machine & Workload Identity.
  # When set, the token must have the "Bot" role as well.
  bot_name: my-bot
  # SuggestedLabels is a set of labels that resources should set when using this
  # token to enroll themselves in the cluster.
  # Currently, only node-join scripts create a configuration according to the suggestion.
  suggested_labels:
    teams: ["sales-eng", "eng", "qa"]
    application: ["demo-product"]
  # SuggestedAgentMatcherLabels is a set of labels to be used by discovery agents to match on resources.
  # When an agent uses this token, the agent should monitor resources that match those labels.
  # For databases, this means adding the labels to `db_service.resources.labels`.
  # Currently, only node-join scripts create a configuration according to the suggestion.
  suggested_agent_matcher_labels:
    teams: ["sales-eng"]

```

## Join methods

### Static tokens

---

DANGER

This join method is inherently less secure because long-lived tokens can be stolen and reused. Relying on it significantly reduces the security benefits of using Teleport. Its usage is strongly discouraged. You should use [ephemeral tokens](#ephemeral-tokens) instead.

---

Static tokens are tokens defined in the Auth Service configuration (`teleport.yaml`). The token name must be kept secret as knowing it allows to join instances to the Teleport cluster.

```
auth_service:
    enabled: true
    # Pre-defined tokens for adding new instances to a cluster. Each token specifies
    # the role a new node will be allowed to assume. The more secure way to
    # add instances is to use `tctl nodes add --ttl` command to generate auto-expiring
    # tokens.
    #
    # We recommend to use tools like `pwgen` to generate sufficiently random
    # tokens of 32+ byte length.
    tokens:
        - "proxy,node:xxxxx"
        - "discovery,app,db:zzzzz"

```

### Ephemeral tokens

Ephemeral tokens are secret tokens created dynamically via the CLI or Teleport API. They are time-bound and are typically created just before joining an instance to the Teleport cluster.

They can be created by the CLI (a strong random value is picked when not specified, default TTL is 30 minutes):

```
$ tctl tokens add --type discovery,app --ttl 15m
```

Or as Teleport resources:

```
kind: token
version: v2
metadata:
  expires: "2023-11-24T21:45:40.104524Z"
  name: abcd123-insecure-do-not-use-this
spec:
  join_method: token
  roles:
    - Discovery
    - App

```

When a Machine & Workload Identity Bot uses an ephemeral join token, the token is deleted.

---

UPGRADE TO BOUND KEYPAIR

New Bot deployments should consider upgrading to the [`bound_keypair` join method](#bound-keypair-bound_keypair).

---

---

SEE ALSO

- How to [Join Services with a Secure Token](https://goteleport.com/docs/installation/agents/join-token.md).
- [Deploying Machine & Workload Identity on Linux](https://goteleport.com/docs/machine-workload-identity/deployment/linux.md)

---

### Bound Keypair: `bound_keypair`

Bound Keypair tokens are an alternative to [secret-based join methods](#secret-based-join-methods) that improve security and flexibility. They are best used on platforms with persistent storage, but can be configured for use in any environment where a secret can be permanently stored.

This join method is recommended for on-prem environments [without TPMs](#trusted-platform-module-tpm) or cloud platforms without a specialized [delegated join method](#delegated-join-methods).

The `bound_keypair` was designed for and works best with Machine & Workload ID bots where certificates are refreshed frequently, but can also be used to join standard Teleport agents (as of Teleport v18.8) which are issued long-lived certificates. Note that Bound Keypair for agents is subject to [certain limitations](https://goteleport.com/docs/reference/machine-workload-identity/bound-keypair/admin-guide.md#limitations-of-bound-keypair-joining-for-teleport-agents) that should be acknowledged before use.

```
kind: token
version: v2
metadata:
  name: example-token
spec:
  # The role list, either `[Bot]` for bots, or a minimal set of roles (e.g.
  # Node, Proxy, App, Kube, DB, WindowsDesktop).
  roles: [Node]

  # Configures this token as a bound keypair token.
  join_method: bound_keypair

  # A bot name is required if `roles: [Bot]` is set above. It must be unset for
  # other node types.
  # bot_name: example

  # Fields related to the bound keypair joining process.
  bound_keypair:
    # Fields related to the initial join attempt.
    onboarding:
      # If set to a public key in SSH authorized_keys format, the
      # joining client must have the corresponding private key to join. This
      # keypair may be created using `tbot keypair create`. If set,
      # `registration_secret` and `must_register_before` are ignored.
      initial_public_key: ""

      # If set to a secret string value, a client may use this secret to perform
      # the first join without pre-registering a public key in
      # `initial_public_key`. If unset and no `initial_public_key` is provided,
      # a random value will be generated automatically into
      # `.status.bound_keypair.registration_secret`.
      registration_secret: ""

      # If set to an RFC 3339 timestamp, attempts to register via
      # `registration_secret` will be denied once the timestamp has elapsed. If
      # more time is needed, this field can be edited to extend the registration
      # period.
      must_register_before: ""

    # Fields related to recovery after certificates have expired.
    recovery:
      # The maximum number of allowed recovery attempts. This value may
      # be raised or lowered after creation to allow additional recovery
      # attempts should the initial limit be exhausted. If `mode` is set to
      # `standard`, recovery attempts will only be allowed if
      # `.status.bound_keypair.recovery_count` is less than this limit. This
      # limit is not enforced if `mode` is set to `relaxed` or `insecure`. This
      # value must be at least 1 to allow for the initial join during
      # onboarding, which counts as a recovery.
      limit: 1

      # The recovery rule enforcement mode. Valid values:
      # - standard (or unset): all configured rules enforced. The recovery limit
      #   and client join state are required and verified. This is the most
      #   secure recovery mode.
      # - relaxed: recovery limit is not enforced, but client join state is
      #   still required. This effectively allows unlimited recovery attempts,
      #   but client join state still helps mitigate stolen credentials.
      # - insecure: neither the recovery limit nor client join state are
      #   enforced. This allows any client with the private key to join freely.
      #   This is less secure, but can be useful in certain situations, like in
      #   otherwise unsupported CI/CD providers. This mode should be used with
      #   care, and RBAC rules should be configured to heavily restrict which
      #   resources this identity can access.
      mode: "standard"

    # If set to an RFC 3339 timestamp, once elapsed, a keypair rotation will be
    # forced on next join if it has not already been rotated. The most recent
    # rotation is recorded in `.status.bound_keypair.last_rotated_at`.
    rotate_after: ""

```

---

SEE ALSO

- [Deploying Machine & Workload Identity with Bound Keypair joining](https://goteleport.com/docs/reference/machine-workload-identity/bound-keypair/getting-started.md)
- [Bound Keypair Reference](https://goteleport.com/docs/reference/machine-workload-identity/bound-keypair.md)

---

### AWS IAM role: `iam`

The IAM join method is available to any Teleport process running anywhere with access to IAM credentials, such as an EC2 instance with an attached IAM role. No specific permissions or IAM policy is required: an IAM role with no attached policies is sufficient. No IAM credentials are required on the Teleport Auth Service.

This is the recommended method to join workload running on AWS.

```
# token.yaml
kind: token
version: v2
metadata:
  # the token name is not a secret because instances must prove that they are
  # running in your AWS account to use this token
  name: iam-token
spec:
  # use the minimal set of roles required (e.g. Node, App, Kube, DB, WindowsDesktop)
  roles: [Node]

  # set the join method allowed for this token
  join_method: iam

  allow:
    # specify the AWS account which Teleport processes may join from
    - aws_account: "111111111111"
    # multiple allow rules are supported
    - aws_account: "222222222222"
    # aws_arn is optional and allows you to restrict the IAM role of joining
    # Teleport processes
    - aws_account: "333333333333"
      aws_arn: "arn:aws:sts::333333333333:assumed-role/teleport-node-role/i-*"

```

---

SEE ALSO

- [Joining Services via AWS IAM Role](https://goteleport.com/docs/installation/agents/aws-iam.md).
- [Deploying Machine & Workload Identity on AWS](https://goteleport.com/docs/machine-workload-identity/deployment/aws.md)

---

### AWS EC2 identity document: `ec2`

The EC2 join method is available to any Teleport process running on an EC2 instance. Only one Teleport process per EC2 instance may use the EC2 join method.

IAM credentials with `ec2:DescribeInstances` permissions are required on your Teleport Auth Service. No IAM credentials are required on the Teleport processes joining the cluster.

---

WARNING

The EC2 join method is not available in Teleport Enterprise Cloud. Teleport Enterprise Cloud customers can use the [IAM join method](#aws-iam-role-iam) or [ephemeral secret tokens](#ephemeral-tokens).

---

```
# token.yaml
kind: token
version: v2
metadata:
  # the token name is not a secret because instances must prove that they are
  # running in your AWS account to use this token
  name: ec2-token
spec:
  # use the minimal set of roles required (e.g. Node, App, Kube, DB, WindowsDesktop)
  roles: [Node]

  # set the join method allowed for this token
  join_method: ec2

  # aws_iid_ttl is the amount of time after the EC2 instance is launched during
  # which it should be allowed to join the cluster. Use a short TTL to decrease
  # the risk of stolen EC2 Instance Identity Documents being used to join your
  # cluster.
  #
  # When launching your first Teleport process using the EC2 join method, you may need to
  # temporarily configure a higher `aws_iid_ttl` value so that you have time
  # to get Teleport set up and configured. This feature works best once Teleport
  # is configured in an EC2 AMI to start automatically on launch.
  aws_iid_ttl: 5m

  allow:
  - aws_account: "111111111111" # your AWS account ID
    aws_regions: # use the minimal set of AWS regions required
    - us-west-1
    - us-west-2

```

---

SEE ALSO

[Joining Services via AWS EC2 Identity Document](https://goteleport.com/docs/installation/agents/aws-ec2.md).

---

### Azure managed identity: `azure`

The Azure join method is available to any Teleport process running in an Azure Virtual Machine.

```
# token.yaml
kind: token
version: v2
metadata:
  # the token name is not a secret because instances must prove that they are
  # running in your Azure subscription to use this token
  name: azure-token
spec:
  # use the minimal set of roles required
  roles: [Node]
  join_method: azure
  azure:
    allow:
      # specify the Azure subscription which Teleport processes may join from
      - subscription: 11111111-1111-1111-1111-111111111111
      # multiple allow rules are supported
      - subscription: 22222222-2222-2222-2222-222222222222
      # resource_groups is optional and allows you to restrict the resource group of
      # joining Teleport processes
      - subscription: 33333333-3333-3333-3333-333333333333
        resource_groups: ["group1", "group2"]
      # tenant can be used to allow joining from any subscription an Azure tenant
      - tenant: 44444444-4444-4444-4444-444444444444

```

---

SEE ALSO

- [Joining Services via Azure Managed Identity](https://goteleport.com/docs/installation/agents/azure.md).
- [Deploying Machine & Workload Identity on Azure](https://goteleport.com/docs/machine-workload-identity/deployment/azure.md)

---

### Azure Devops: `azure_devops`

The Azure DevOps is available to any Teleport process running in an Azure DevOps pipeline. This join method is typically used with [Machine & Workload Identity](https://goteleport.com/docs/machine-workload-identity/introduction.md) to access Teleport-protected resources in Azure DevOps pipelines without the use of long-lived secrets.

```
# token.yaml
kind: token
version: v2
metadata:
  # the token name is not a secret because instances must prove that they are
  # running in your Azure DevOps organization to use this token
  name: azure-devops-token
spec:
  roles: [Bot]
  join_method: azure_devops
  bot_name: my-bot
  azure_devops:
    # the UUID of the Azure DevOps organization that the pipeline will be
    # joining from. Joins from pipelines in other organizations will be
    # rejected.
    organization_id: 11111111-1111-1111-1111-111111111111
    # a list of rules that determine which Azure DevOps pipelines can use this
    # token to join. At least one must be specified, and each rule must define
    # at least the `sub`, `project_name` or `project_id` field.
    allow:
        # the `sub` field is a unique identifier for the pipeline in Azure DevOps.
        # It is a combination of the organization, project, and pipeline name.
        # The format is `p://<organization>/<project>/<pipeline>`.
      - sub: p://my-organization/my-project/my-pipeline
        # the `project_name` field is the name of the Azure DevOps project the
        # pipeline is in.
        project_name: my-project
        # the `pipeline_name` field is the name of the Azure DevOps pipeline.
        pipeline_name: my-pipeline
        # the `project_id` field is the unique identifier for the Azure DevOps
        # project the pipeline is in.
        project_id: 22222222-2222-2222-2222-222222222222
        # the `definition_id` is the unique identifier for the pipeline
        # definition within the Azure DevOps project.
        definition_id: 1
        # the `repository_uri` is the URI of the source code repository that
        # the pipeline is running against.
        repository_uri: https://github.com/gravitational/teleport.git
        # the `repository_version` is the commit SHA of the source code that
        # the pipeline is running against.
        repository_version: e6b9eb29a288b27a3a82cc19c48b9d94b80aff36
        # the `repository_ref` is the branch or tag of the source code that
        # the pipeline is running against.
        repository_ref: refs/heads/main

```

---

SEE ALSO

- [Deploying Machine & Workload Identity on Azure DevOps](https://goteleport.com/docs/machine-workload-identity/deployment/azure-devops.md)

---

### Env0: `env0`

The Env0 join method is available to workloads running in the Env0 cloud environment. The "Enable OIDC during deployments" option must be enabled for tokens to be issued into runner environments.

This join method is typically used by the Teleport Terraform provider to authenticate to Teleport from the Env0 cloud environment. It cannot be used to join Terraform runs on other platforms and dedicated join methods should be used instead.

The `env0` join method requires Teleport v18.4.0 or later.

```
kind: token
version: v2
metadata:
  name: env0
spec:
  roles: [Bot]
  join_method: env0

  # This must match a bot name, created either with `tctl bots add` or by
  # creating a `bot` resource.
  bot_name: env0

  env0:
    allow:
      # organization_id and one of either project_name or project_id must be
      # set. All other fields are optional and only checked if set.
      # For more information on possible values, see Env0's documentation:
      # https://docs.envzero.com/guides/integrations/oidc-integrations#format-of-the-openid-connect-id-token
      - organization_id: "00000000-0000-0000-0000-000000000000"

        # A unique project identifier. Either this field or `project_name` must
        # be set.
        project_id: "00000000-0000-0000-0000-000000000000"

        # The project name. Either this field or `project_id` must be set.
        project_name: ExampleProject

        # A unique template identifier.
        template_id: "00000000-0000-0000-0000-000000000000"

        # The template name, optional.
        template_name: ExampleTemplate

        # The unique environment ID.
        environment_id: "00000000-0000-0000-0000-000000000000"

        # The environment name.
        environment_name: ExampleEnvironment

        # The workspace name.
        workspace_name: WorkspaceName

        # The deployment type, including "deploy", "destroy", "prPlan", "task"
        deployment_type: ""

        # The email address of the user that started the deployment.
        deployer_email: ""

        # A custom value provided via the `ENV0_OIDC_TAG` environment variable
        env0_tag: ""

```

---

SEE ALSO

- [Run the Teleport Terraform Provider on Env0](https://goteleport.com/docs/configuration/terraform-provider/env0.md)

---

### GCP service account: `gcp`

The GCP join method is available to any Teleport process running on a GCP VM. The VM must have a [service account](https://cloud.google.com/compute/docs/access/create-enable-service-accounts-for-instances) assigned to it (the default service account is fine). No IAM roles are required on the Teleport process joining the cluster.

```
# token.yaml
kind: token
version: v2
metadata:
  # the token name is not a secret because instances must prove that they are
  # running in your GCP project to use this token
  name: gcp-token
spec:
  # use the minimal set of roles required (e.g. Node, Proxy, App, Kube, DB, WindowsDesktop)
  roles: [Node]

  # set the join method allowed for this token
  join_method: gcp

  gcp:
    allow:
      # The GCP project ID(s) that VMs can join from.
      - project_ids: ["example-project-id"]
        # (Optional) The locations that VMs can join from. Note: both regions and
        # zones are accepted.
        locations: ["us-west1", "us-west2-a"]
        # (Optional) The email addresses of service accounts that VMs can join
        # with.
        service_accounts: ["example@example.com"]

```

---

SEE ALSO

- How to [Join Services with GCP](https://goteleport.com/docs/installation/agents/gcp.md).
- [Deploying Machine & Workload Identity on GCP](https://goteleport.com/docs/machine-workload-identity/deployment/gcp.md)

---

### Generic OIDC: `generic_oidc`

The `generic_oidc` join method can be used to join bots and agents by authenticating via any OIDC-compatible provider. Any provider can be specified provided it meets certain minimum requirements, and you can specify your own joining rules to ensure only trusted clients or workloads are allowed to join.

Note that where available, dedicated provider-specific join methods are still preferred. Dedicated join methods, even those that themselves authenticate via OIDC, are individually vetted and are designed to ensure a relatively secure configuration baseline has been met. When using `generic_oidc`, you are solely responsible for the joining configuration and must ensure all rules are valid and secure.

The `generic_oidc` join method requires Teleport v18.11.0 or later.

```
kind: token
version: v2
metadata:
  # name identifies the token. When configuring a bot or node to join using this
  # token, this name should be specified.
  name: generic-oidc-token
spec:
  # For Machine & Workload Identity bots, roles will always be "Bot". For
  # standard Teleport agents, roles may include "Node", "Kube", "App", "db", or
  # similar, depending on the desired services.
  roles: [Node]

  # This field is always "generic_oidc" for Generic OIDC joining.
  join_method: generic_oidc

  # bot_name specifies the name of the bot that this token will grant access to
  # when it is used. If joining a standard Teleport agent, this field should be
  # omitted. It is required for bots.
  # bot_name: generic-oidc-demo

  generic_oidc:
    # The OIDC issuer. Must exactly match the `iss` value in incoming OIDC
    # tokens. This value is always required.
    #
    # Unless `static_jwks` is configured, this issuer must be accessible over
    # HTTPS to the Teleport cluster and must serve valid OIDC metadata,
    # including discovery configuration and JWKS keys.
    issuer: https://example.com

    # If set, this flag allows the use of HTTP-only issuers. Not recommended for
    # production use.
    # insecure_allow_http_issuer: false

    # The audience (`aud`) value to require in the incoming JWTs. This value is
    # always required.
    #
    # Note that not all issuers allow you to configure or request an audience
    # value of your choosing. For issuers that require use of prescribed `aud`
    # values, that value should be entered here exactly.
    #
    # Otherwise, for providers that do allow you to configure or request a
    # value, we recommend making the value unique to this cluster and join
    # token. You can include your Teleport cluster name (teleport.example.com)
    # and the name of the token, as shown below, or use a random UUID if you
    # prefer.
    audience: teleport.example.com/generic-oidc-token

    # The TLS CA certificate or certificates, if your OIDC provider's TLS
    # certificates are not trusted by the standard system trust store. If set,
    # this value replaces the system CA store outright, so you can include
    # multiple concatenated certificates if necessary.
    #
    # The CAs specified here are only used to validate requests using this token
    # and will not be used to verify any other join attempts or TLS connections
    # for other Teleport features. Be aware that if the issuer's TLS certificate
    # is rotated such that it is no longer trusted by the CA certs specified
    # here, join attempts will be rejected and this token will need to be
    # updated to include the updated CA certificates.
    #
    # Most users will not need to configure this value.
    #
    # tls_ca: |
    #   -----BEGIN CERTIFICATE-----
    #   ...
    #   -----END CERTIFICATE-----

    # These fields perform simple equality matches against the incoming JWT
    # using "AND" semantics. Rules are written by mirroring the structure of the
    # JWT, and each written value must be equal to the value in the JWT
    # presented by the client.
    #
    # These field rules can be used as simple "global" matchers that apply to
    # all join attempts using this token. For example, you can use this to
    # ensure all `allow_any` rules also check `organization_name` to ensure they
    # can never accidentally skip an important check.
    #
    # If any rules are specified here, all must match. If any rules are
    # specified in `allow_any`, these rules are evaluated first, if any exist,
    # and `allow_any` is only evaluated if all of these checks pass. If no rules
    # are specified here, only `allow_any` rules are evaluated. At least one
    # rule must exist between `must_match_fields` and `allow_any`.
    #
    # Note the following limitations for field rules:
    # - This field currently cannot be configured via the Teleport Terraform
    #   provider and `allow_any` must be used instead.
    # - Strings, numbers, booleans, and nested objects are supported.
    # - List values are currently not supported.
    # - Integer comparisons must be less than 2^53-1, as integers larger than
    #   this cannot be accurately represented in JSON's 64-bit floating point
    #   number type. If either a rule or incoming value is larger than this, the
    #   join attempt will be rejected.
    #
    # NOTE: must_match_fields is currently NOT SUPPORTED in Teleport's Terraform
    # provider, and any rules you specify here will be SILENTLY IGNORED. If
    # using the Terraform provider, you must rely exclusively on `allow_any`
    # rules instead.
    #
    # NOTE: must_match_fields currently has limited support if using Teleport's
    # Kubernetes operator to provision resources. Nested fields are currently
    # not supported and will result in an error at creation time. Top-level
    # fields (direct children of `must_match_fields`) will work as expected.
    must_match_fields:
      organization_name: "acme-corp"

      # Fields can be nested freely to match the structure of the incoming JWT.
      example:
        project_id: example-1234567

        # Numeric comparisons are supported, but be mindful of the datatype as
        # determined by YAML parsing rules.
        # This will be parsed as a number, and the datatype of the equivalent
        # field on the incoming JWT must also be a number. To compare as a
        # string, it must be quoted, e.g.: "1234"
        number_field: 1234

        # Boolean values are supported, but as above, this also requires that
        # the equivalent field on the incoming JWT is a boolean. To compare it
        # as a string, the value must be quoted, e.g.: "true"
        boolean_field: true

    # If specified, at least one of these rules must match. These are evaluated
    # with "OR" semantics, after all `must_match_fields` rules have been
    # evaluated successfully (if any were written). At least one rule must be
    # written between `must_match_fields` and `allow_any`.
    #
    # Note that for a given entry, at most one of `expression` or `conditions`
    # can be configured.
    allow_any:
      # A Teleport predicate expression. Claims are available under the `claims`
      # object.
      # Note the following limitations with Teleport's predicate language and
      # claim evaluation:
      # - Numbers cannot be compared; use `conditions` or `must_match_fields`
      #   for numeric comparisons instead.
      # - Lists must be wrapped in `set()` for use with most predicate
      #   functions.
      - expression: 'claims.organization_name == "acme-corp"'

      # A list of simple field conditions. Unlike expressions, attributes are
      # not prefixed with "claims" and instead are a dot-separated list of
      # fields starting from the top level of the JWT.
      #
      # Valid operators include: eq, not_eq, in, not_in
      - conditions:
        - attribute: email_verified
          eq:
            value: "true"

        # Nested fields are supported. This denies join requests where the
        # project named "invalid-project" is present in the JWT.
        - attribute: example.project_name
          not_eq:
            value: "invalid-project"

        # `in` can be used to accept one from a set of values, for example this
        # allows join attempts where `project_name` is any of "foo", "bar", or
        # "baz".
        - attribute: example.project_name
          in:
            values: [foo, bar, baz]

        # `not_in` can be used to exclude a set of values, for example this
        # denies join attempts where `zone` is `us-central1-a|b|c`
        - attribute: zone
          not_in:
            values: ["us-central1-a", "us-central1-b", "us-central1-c"]

```

---

SEE ALSO

- [Deploying Machine & Workload Identity on arbitrary OIDC providers](https://goteleport.com/docs/machine-workload-identity/deployment/generic-oidc.md)
- [Joining Services with any OIDC provider via Generic OIDC](https://goteleport.com/docs/installation/agents/generic-oidc.md)

---

### GitHub Actions: `github`

Teleport supports secure joining on both GitHub-hosted and self-hosted GitHub Actions runners as well as GitHub Enterprise Server. This join method is typically used with [Machine & Workload Identity](https://goteleport.com/docs/machine-workload-identity/introduction.md) to access Teleport-protected resources in GitHub Actions pipelines.

```
kind: token
version: v2
metadata:
  # name identifies the token. When configuring a bot or node to join using this
  # token, this name should be specified.
  name: github-token
spec:
  # For Machine & Workload Identity via GitHub joining, roles will always be
  # "Bot" and  join_method will always be "github".
  roles: [Bot]
  join_method: github

  # bot_name specifies the name of the bot that this token will grant access to
  # when it is used.
  bot_name: github-demo

  github:
    # enterprise_server_host allows joining from GitHub Actions workflows in a
    # GitHub Enterprise Server instance. For normal situations, where you are
    # using github.com, this option should be omitted. If you are using GHES,
    # this value should be configured to the hostname of your GHES instance.
    enterprise_server_host: ghes.example.com

    # static_jwks allows the JSON Web Key Set (JWKS) used to verify the token
    # issued by GitHub Actions to be overridden. This can be used in scenarios
    # where the Teleport Auth Service is unable to reach a GHES server.
    #
    # This field is optional and should only be used with GitHub Enterprise
    # Server. When unspecified, the JWKS will be fetched automatically using the
    # GHES server specified in `enterprise_server_host`.
    static_jwks: |
      {"keys":[--snip--]}

    # enterprise_slug allows the slug of a GitHub Enterprise organisation to be
    # included in the expected issuer of the OIDC tokens. This is for
    # compatibility with the include_enterprise_slug option in GHE.
    #
    # This field should be set to the slug of your Github Enterprise organization if this is enabled. If
    # this is not enabled, then this field must be left empty. This field cannot
    # be specified if `enterprise_server_host` is specified.
    #
    # See https://docs.github.com/en/enterprise-cloud@latest/actions/deployment/security-hardening-your-deployments/about-security-hardening-with-openid-connect#customizing-the-issuer-value-for-an-enterprise
    # for more information about customized issuer values.
    enterprise_slug: slug

    # allow is an array of rule configurations for what GitHub Actions workflows
    # should be allowed to join. All options configured within one allow entry
    # must be satisfied for the GitHub Actions run to be allowed to join. Where
    # multiple allow entries are specified, any run which satisfies all of the
    # options within a single entry will be allowed to join.
    #
    # An allow entry must include at least one of:
    # - repository
    # - repository_owner
    # - sub
    # - enterprise
    # - enterprise_id
    allow:
      - # repository is a fully qualified (e.g. including the owner) name of a
        # GitHub repository.
        repository: gravitational/teleport
        # repository_owner is the name of an organization or user that a
        # repository belongs to.
        repository_owner: gravitational
        # workflow is the exact name of a workflow as configured in the GitHub
        # Action workflow YAML file.
        workflow: my-workflow
        # environment is the environment associated with the GitHub Actions run.
        # If no environment is configured for the GitHub Actions run, this will
        # be empty.
        environment: production
        # actor is the GitHub username that caused the GitHub Actions run,
        # whether by committing or by directly dispatching the workflow.
        actor: octocat
        # ref is the git ref that triggered the action run.
        ref: refs/heads/main
        # ref_type is the type of the git ref that triggered the action run.
        ref_type: branch
        # sub is a concatenated string of various attributes of the workflow
        # run. GitHub explains the format of this string at:
        # https://docs.github.com/en/actions/deployment/security-hardening-your-deployments/about-security-hardening-with-openid-connect#example-subject-claims
        sub: repo:gravitational/example-repo:environment:production
        # enterprise is the name of the enterprise that owns the repository.
        # This is only populated for repositories owned by a GitHub Enterprise.
        #
        # Specifying only this value will allow any GitHub Actions workflow
        # running in any repository belonging to this enterprise to join.
        enterprise: my-enterprise
        # enterprise_id is the ID of the enterprise that owns the repository.
        # This is only populated for repositories owned by a GitHub Enterprise.
        #
        # Specifying only this value will allow any GitHub Actions workflow
        # running in any repository belonging to this enterprise to join.
        enterprise_id: "123456"

```

---

SEE ALSO

- [Deploying Machine & Workload Identity on GitHub Actions](https://goteleport.com/docs/machine-workload-identity/deployment/github-actions.md)

---

#### GitHub Actions helpers

We offer a series of off-the-shelf GitHub Actions to use in your workflows when utilizing Teleport Machine & Workload Identity and GitHub Actions.

More information about these individual actions can be found in their GitHub repositories:

- <https://github.com/teleport-actions/setup>
- <https://github.com/teleport-actions/auth>
- <https://github.com/teleport-actions/auth-k8s>
- <https://github.com/teleport-actions/auth-application>

If you experience problems when using these actions, please raise an issue in their source repository: <https://github.com/teleport-actions/root>.

### CircleCI: `circleci`

This join method is typically used with [Machine & Workload Identity](https://goteleport.com/docs/machine-workload-identity/introduction.md) to access Teleport-protected resources in Circle CI pipelines.

```
kind: token
version: v2
metadata:
  name: example-bot
spec:
  roles: [Bot]
  join_method: circleci
  bot_name: example
  circleci:
    organization_id: $ORGANIZATION_ID
    # allow specifies the rules by which the Auth Service determines if `tbot`
    # should be allowed to join.
    allow:
      - # CircleCI context id. See the CircleCI Machine & Workload Identity
        # guide to learn how to create a context and recover its ID.
        context_id: 00000000-0000-0000-0000-000000000000
        # CircleCI projectID.
        project_id: 1234

```

---

SEE ALSO

- [Deploying Machine & Workload Identity on Circle CI](https://goteleport.com/docs/machine-workload-identity/deployment/circleci.md)

---

### GitLab: `gitlab`

Teleport supports secure joining on both cloud-hosted and self-hosted GitLab instances. **The minimum supported GitLab version is 15.7**.

This join method is typically used with [Machine & Workload Identity](https://goteleport.com/docs/machine-workload-identity/introduction.md) to access Teleport-protected resources in Gitlab CI pipelines.

```
kind: token
version: v2
metadata:
  # name identifies the token. When configuring a bot or node to join using this
  # token, this name should be specified.
  name: gitlab-demo
spec:
  # The Bot role indicates that this token grants access to a bot user, rather
  # than allowing a node to join.
  roles: [Bot]
  # join_method for GitLab joining will always be "gitlab".
  join_method: gitlab

  # bot_name specifies the name of the bot that this token will grant access to
  # when it is used.
  bot_name: gitlab-demo

  gitlab:
    # domain should be the domain of your GitLab instance. If you are using
    # GitLab's cloud hosted offering, omit this field entirely.
    domain: gitlab.example.com
    # static_jwks allows the JSON Web Key Set (JWKS) used to verify the token
    # issued by GitLab to be overridden. This can be used in scenarios
    # where the Teleport Auth Service is unable to reach a GitLab server.
    #
    # This field is optional. When unspecified, the JWKS will be fetched
    # automatically using the value from the domain field and OIDC.
    static_jwks: |
      {"keys":[--snip--]}
    # allow is an array of rule configurations for what GitLab CI jobs should be
    # allowed to join. All options configured within one allow entry
    # must be satisfied for the GitLab CI run to be allowed to join. Where
    # multiple allow entries are specified, any job which satisfies all of the
    # options within a single entry will be allowed to join.
    #
    # An allow entry must include at least one of:
    # - project_path
    # - namespace_path
    # - sub
    # This ensures that GitLab CI runs in other GitLab user's projects are not
    # able to access your Teleport cluster.
    allow:
      # project_path restricts joins to jobs that originate within the
      # specified project.
      #
      # This field supports glob-style matching:
      # - Use '*' to match zero or more characters.
      # - Use '?' to match any single character.
      - project_path: my-user/my-project
        # namespace_path restricts joins to any run within project that exists
        # within the specified namespace. A namespace will either be a username
        # or the name of a group.
        #
        # This field supports glob-style matching:
        # - Use '*' to match zero or more characters.
        # - Use '?' to match any single character.
        namespace_path: my-user
        # pipeline_source restricts joins to jobs triggered by certain criteria,
        # e.g. triggered through the web interface.
        pipeline_source: web
        # environment restricts joins to jobs that are associated with the
        # specified environment
        environment: production
        # ref_type restricts joins to jobs that were triggered by a specific
        # type of git reference. Either `branch` or `tag`.
        ref_type: branch
        # ref restricts joins to jobs that were triggered by a specific git
        # reference. Combine this with `ref_type` to create allow rules that
        # can only be triggered by a specific branch or tag.
        #
        # This field supports glob-style matching:
        # - Use '*' to match zero or more characters.
        # - Use '?' to match any single character.
        ref: main
        # sub is a single string that concatenates the project_path, ref_type
        # and ref. This can be used to restrict joins using a single string,
        # whilst also describing a specific project and git ref.
        #
        # It is better to use the individual fields, as it is easy to mis-format
        # the sub string.
        #
        # This field supports glob-style matching:
        # - Use '*' to match zero or more characters.
        # - Use '?' to match any single character.
        sub: project_path:my-user/my-project:ref_type:branch:ref:main
        # user_login restricts joins to jobs that were triggered by a specific
        # username.
        user_login: octocat
        # user_email restricts joins to jobs that were triggered by a specific
        # user with the given email
        user_email: octo.cat@example.com
        # ref_protected if set to true restricts joins to jobs running against a
        # protected ref.
        # If omitted, the protection status of the ref is not checked.
        ref_protected: true
        # environment_protected if set to true restricts joins to jobs running
        # against a protected ref.
        # If omitted, the protection status of the ref is not checked.
        environment_protected: true
        # ci_config_sha restricts joins to jobs that are using a specific
        # commit of CI configuration.
        ci_config_sha: ffffffffffffffffffffffffffffffffffffffff
        # ci_config_ref_uri restricts joins to jobs that are using a specific
        # CI configuration source.
        ci_config_ref_uri: gitlab.example.com/my-group/my-project//.gitlab-ci.yml@refs/heads/main
        # deployment_tier restricts joins to jobs that are deploying to a
        # specific deployment_tier.
        deployment_tier: production
        # project_visibility restricts joins to jobs that are running against a
        # project with a specific visibility configuration.
        project_visibility: public

```

---

SEE ALSO

- [Deploying Machine & Workload Identity on GitLab CI](https://goteleport.com/docs/machine-workload-identity/deployment/gitlab.md)

---

### Kubernetes: `kubernetes`

The Kubernetes join methods exists in three variants:

- [in-cluster](#kubernetes-in-cluster)
- [JWKS](#kubernetes-jwks)
- [OIDC](#kubernetes-oidc)

#### Kubernetes In-cluster

Kubernetes in-cluster joining is available for any Teleport process running in the same Kubernetes cluster as the Auth Service. It uses the Kubernetes ServiceAccount tokens to validate the pod identity. The method relies on the [Kubernetes TokenReview API](https://kubernetes.io/docs/reference/kubernetes-api/authentication-resources/token-review-v1/) which is typically only reachable from within the Kubernetes cluster. Because of this limitation, this join method is only available for self-hosted Teleport clusters in Kubernetes.

This method should be preferred when available as tokens are revoked as soon as the pod enters the `Terminated` state.

```
# token.yaml
kind: token
version: v2
metadata:
  # The token name is not a secret as the Kubernetes join method relies on the
  # Kubernetes signature to establish trust and not on the join token name.
  name: kubernetes-token
  # set a long expiry time, the default for tokens is only 30 minutes
  expires: "2050-01-01T00:00:00Z"
spec:
  # Use the minimal set of system roles required.
  roles: [App]

  # set the join method allowed for this token
  join_method: kubernetes

  kubernetes:
    # If type is not specified, it defaults to in_cluster
    type: in_cluster
    allow:
      # Service account names follow the format "namespace:serviceaccountname".
      - service_account: "teleport-agent:teleport-app-service"

```

---

SEE ALSO

- [Joining Services via Kubernetes ServiceAccount Token](https://goteleport.com/docs/installation/agents/kubernetes.md)

---

#### Kubernetes JWKS

Kubernetes JWKS joining is available for any Teleport process running in Kubernetes. The Auth Service does not have to run in Kubernetes so this method can be used with any Teleport cluster, including Teleport Cloud. This join method works by exporting the public Kubernetes signing keys and using them to validate Kubernetes SA token signatures. The signature validation can be performed by an Auth Service without access to the Kubernetes.

```
kind: token
version: v2
metadata:
  name: example
spec:
  roles: [App]
  join_method: kubernetes
  kubernetes:
    # static_jwks configures the Auth Service to validate the JWT presented by
    # `tbot` using the public key from a statically configured JWKS.
    type: static_jwks
    static_jwks:
      jwks: |
        # Place the kubernetes JWKS here (`kubectl get --raw /openid/v1/jwks`)
        {"keys":[--snip--]}
    # allow specifies the rules by which the Auth Service determines if the node
    # should be allowed to join.
    allow:
      - service_account: "namespace:serviceaccount"

```

---

WARNING

After rotating the Kubernetes CA, you must update the Kubernetes JWKS tokens to contain the new Kubernetes signing keys (update the `spec.kubernetes.static_jwks.jwks` field).

---

---

SEE ALSO

- [Deploying Machine & Workload Identity on Kubernetes](https://goteleport.com/docs/machine-workload-identity/deployment/kubernetes.md)

---

#### Kubernetes OIDC

Kubernetes OIDC joining is available for any Teleport process running in Kubernetes where the cluster issues service account tokens from a publicly accessible, OIDC-compliant issuer.

This feature makes use of the Kubernetes [Service Account Issuer Discovery](https://kubernetes.io/docs/tasks/configure-pod-container/configure-service-account/#service-account-issuer-discovery) feature, added in Kubernetes 1.21, to verify Kubernetes workloads. Note that some providers, like Amazon EKS, may require additional configuration to enable OIDC joining.

Unlike the `static_jwks` variant described above, this method fetches JWKS keys from the upstream provider dynamically and does not need to be reconfigured if keys are rotated, which providers like EKS do frequently. However, not all Kubernetes implementations have accessible OIDC endpoints.

---

SUPPORTED TELEPORT VERSION

To use Kubernetes OIDC joining, your Teleport cluster must be running at least version 18.1.5.

---

```
kind: token
version: v2
metadata:
  name: example
spec:
  roles: [App]
  join_method: kubernetes
  kubernetes:
    # oidc configures the Auth Service to validate the JWT presented by `tbot`
    # using the public keys published by the configured OIDC issuer.
    type: oidc
    oidc:
      # Issuer must be a fully-qualified HTTPS URL and may vary between
      # providers.
      issuer: https://oidc.eks.us-west-2.amazonaws.com/id/my-cluster
    # allow specifies the rules by which the Auth Service determines if the node
    # should be allowed to join.
    allow:
      - service_account: "namespace:serviceaccount"

```

---

SEE ALSO

- [Deploying Machine & Workload Identity on Kubernetes with OIDC](https://goteleport.com/docs/machine-workload-identity/deployment/kubernetes-oidc.md)

---

### Trusted Platform Module: `tpm`

The `tpm` join method is a secure way for Bots and Agents to authenticate with the Teleport Auth Service without using any shared secrets. Instead of using a shared secret, the unique identity of the host's Trusted Platform Module (TPM) and public key cryptography is used to authenticate the host.

In environments where there is no other form of identity available to machines, e.g. on-prem, this is the most secure method for joining. It avoids the need to distribute a shared secret as is needed for the `token` join method.

A Trusted Platform Module (TPM) is a secure, physical cryptoprocessor that is installed on a host. TPMs can store cryptographic material and perform a number of cryptographic operations, without exposing the cryptographic material to the operating system. Each TPM has a unique key pair burned-in known as the Endorsement Key (EK). This key does not change, even if the host operating system is reinstalled.

Some TPMs also contain an X.509 certificate for this key pair that is signed by the manufacturer's CA. This is known as the EK Certificate (EKCert). This certificate can be used by the TPM to prove to a third-party (who trusts the manufacturer's CA) that the TPM is genuine and abides by the TPM specification.

When using the `tpm` join method, you must first query the TPM's public key and then create a join token that explicitly allows this public key. To list information about the detected TPM, run the `teleport tpm identify` command.

If you have a large number of hosts, it may make sense to use automation tooling such as Ansible to query the TPMs across your fleet and then generate join tokens.

---

WARNING

The `tpm` join method is currently not compatible with FIPS.

---

```
kind: token
version: v2
metadata:
  # name identifies the token. When configuring a bot or node to join using this
  # token, this name should be specified.
  name: tpm-token
spec:
  # For Machine & Workload Identity via TPM joining, roles will always be "Bot"
  # and join_method will always be "tpm".
  roles: [Bot]
  join_method: tpm

  # bot_name specifies the name of the bot that this token will grant access to
  # when it is used.
  bot_name: tpm-demo

  # tpm specifies the TPM join method specific configuration for this token.
  tpm:
    # ekcert_allowed_cas is a list of CA certificates that will be used to
    # validate TPM EKCerts. These should be PEM wrapped.
    #
    # When specified, joining TPMs must present an EKCert signed by one of the
    # specified CAs. TPMs that do not present an EKCert will be not permitted to
    # join.
    #
    # When unspecified, TPMs will be allowed to join with either an EKCert or an
    # EKPubHash.
    ekcert_allowed_cas:
      - |
        -----BEGIN CERTIFICATE-----
        ... CA Certificate Data ...
        -----END CERTIFICATE-----
    # allow is a list of Rules, the presented TPM must match one allow rule to
    # be permitted to join using this token.
    allow:
        # description is a human-readable description of the rule. It has no
        # bearing on whether a TPM is allowed to join, but can be used to
        # associate a rule with a specific host (e.g. the asset tag of the server
        # in which the TPM resides).
      - description: "example-build-server-100"
        # ek_public_hash is the SHA256 hash of the EKPub marshaled in PKIX format
        # and encoded in hexadecimal. This value will also be checked when a TPM
        # has submitted an EKCert, and the public key in the EKCert will be used
        # for this check.
        ek_public_hash: "d4b4example6fabfc568d74f2example6c35a05337d7af9a6example6c891aa6"
        # ek_certificate_serial is the serial number of the EKCert in hexadecimal
        # with colon separated nibbles. This value will not be checked when a TPM
        # does not have an EKCert configured. Setting this field requires that
        # either ek_public_hash be set or a certificate be configured in
        # ekcert_allowed_cas so that the integrity of the certificate with the
        # serial number can be verified.
        ek_certificate_serial: "01:23:45:67:89:ex:am:pl:e0:23:45:67:89:ab:cd:ef"

```

---

SEE ALSO

- [Deploying Machine & Workload Identity on Linux: TPM](https://goteleport.com/docs/machine-workload-identity/deployment/linux-tpm.md)

---

### Terraform Cloud: `terraform_cloud`

This join method is used to authenticate using Terraform Cloud Workload Identity. It is typically used by the Teleport Terraform provider on either HCP Terraform or self-hosted Terraform Enterprise. It can not be used to join Terraform runs on other platforms and dedicated join methods should be used instead.

---

ENTERPRISE

Support for self-hosted Terraform Enterprise requires Teleport Enterprise.

---

```
kind: token
version: v2
metadata:
  name: terraform
spec:
  roles: [Bot]
  join_method: terraform_cloud

  # This must match a bot name, created either with `tctl bots add` or by
  # creating a `bot` resource.
  bot_name: terraform

  terraform_cloud:
    # Manually override the expected audience. If unset, defaults to the
    # Teleport cluster name. It is not recommended to override this value.
    audience: ''

    # Specify the hostname of a Terraform Enterprise instance. Overriding this
    # value to use Terraform Enterprise requires Teleport Enterprise.
    # If unset, refers to the public `app.terraform.io` instance.
    hostname: ''

    allow:
      # At least one of `organization_name` or `organization_id` must be set.
      # Values are case and whitespace sensitive.
      - organization_name: OrgName
        organization_id: org-foo

        # At least one of `project_name`, `project_id`, `workspace_name`, or
        # `workspace_id` must also be set.
        project_name: ProjectName
        project_id: prj-bar

        # If no `workspace_name` or `workspace_id` are set, all workspaces
        # within the specified project will be allowed to join.
        workspace_name: WorkspaceName
        workspace_id: ws-baz

        # If set, requires that a run be using a particular run phase. For
        # example, this could allow a particular run to only be used for
        # planning. Valid values: empty, `plan`, or `apply`.
        run_phase: ''

```

---

SEE ALSO

- [Run the Teleport Terraform Provider on Terraform Cloud](https://goteleport.com/docs/configuration/terraform-provider/terraform-cloud.md)

---

### Spacelift: `spacelift`

This join method is used to authenticate using Spacelift. It is typically used by the Teleport Terraform provider on Spacelift (including self-hosted deployments).

```
kind: token
version: v2
metadata:
  name: spacelift
spec:
  roles: [Bot]
  join_method: spacelift

  # This must match a bot name, created either with `tctl bots add` or by
  # creating a `bot` resource.
  bot_name: spacelift

  spacelift:
    # hostname should be the hostname of your Spacelift tenant.
    hostname: example.app.spacelift.io
    # enable_glob_matching enables glob-style matching for the allow rules.
    enable_glob_matching: true
    # allow specifies rules that control which Spacelift executions will be
    # granted access. Those not matching any allow rule will be denied.
    allow:
      # space_id identifies the space that the module or stack resides within.
      #
      # This field supports glob-style matching when the enable_glob_matching field is true:
      # - Use '*' to match zero or more characters.
      # - Use '?' to match any single character.
    - space_id: root
      # caller_type is the type of caller_id. This must be `stack` or `module`.
      caller_type: stack
      # caller_id is the id of the caller. e.g. the name of the stack or module.
      #
      # This field supports glob-style matching when the enable_glob_matching field is true:
      # - Use '*' to match zero or more characters.
      # - Use '?' to match any single character.
      caller_id: my-stack
      # scope is the scope of the token - either `read` or `write`.
      # See https://docs.spacelift.io/integrations/cloud-providers/oidc/#about-scopes
      scope: read

```

---

SEE ALSO

- [Run the Teleport Terraform Provider on Spacelift](https://goteleport.com/docs/configuration/terraform-provider/spacelift.md)

---

### Bitbucket Pipelines: `bitbucket`

This join method is used to authenticate using Bitbucket's support for OpenID Connect, and is typically used to allow either Machine & Workload Identity's `tbot` or the Teleport Terraform provider to authenticate to Teleport without use of shared secrets.

```
kind: token
version: v2
metadata:
  name: example-bot
spec:
  roles: [Bot]
  join_method: bitbucket
  bot_name: example
  bitbucket:
    # The URL of the workspace-specific OIDC identity provider. This can be
    # found in the repository settings under "Pipelines" and "OpenID Connect".
    identity_provider_url: $IDENTITY_PROVIDER_URL

    # The audience of the OIDC tokens issued by Bitbucket. This can be found in
    # the repository settings under "Pipelines" and "OpenID Connect".
    audience: $AUDIENCE

    # allow specifies the rules by which the Auth Service determines if `tbot`
    # should be allowed to join. All parameters in a given allow entry must
    # match for the join attempt to succeed, but many allow rules may be
    # provided. One or both of `workspace_uuid` and `repository_uuid` are
    # required; all other fields are optional.
    allow:
      - # The UUID of a workspace whose runs should be allowed to connect. This
        # value can be found in the repository settings under "Pipelines" and
        # "OpenID Connect". It must be enclosed in braces, i.e. `{...}`. At
        # least `workspace_uuid` or `repository_uuid` must be provided.
        workspace_uuid: '{WORKSPACE_UUID}'

        # The UUID of a repository whose runs should be allowed to connect. This
        # value can be found in the repository settings under "Pipelines" and
        # "OpenID Connect". It must be enclosed in braces, i.e. `{...}`. At
        # least `workspace_uuid` or `repository_uuid` must be provided.
        repository_uuid: '{REPOSITORY_UUID}'

        # If set, only steps tagged with the deployment environment linked to
        # this UUID will be allowed to connect. This value can be found in the
        # repository settings under "Pipelines" and "OpenID Connect" when a
        # deployment environment is selected from the drop-down menu. It must be
        # enclosed in braces, i.e. `{...}`. Optional.
        deployment_environment_uuid: '{DEPLOYMENT_ENVIRONMENT_UUID}'

        # If set, only workflows running on the named branch will be allowed to
        # connect. Optional.
        branch_name: "main"

```

---

SEE ALSO

- [Deploying Machine & Workload Identity on Bitbucket Pipelines](https://goteleport.com/docs/machine-workload-identity/deployment/bitbucket.md)

---

### Oracle Cloud: `oracle`

The Oracle join method is available to any Teleport process running on an Oracle Cloud Compute instance.

```
# token.yaml
kind: token
version: v2
metadata:
  # The token name is not a secret because instances must prove that they are
  # running in your Oracle tenant to use this token.
  name: oracle-token
spec:
  # Use the minimal set of roles required (e.g. Node, Proxy, App, Kube, DB, WindowsDesktop).
  roles: [Node]

  # Set the join method allowed for this token.
  join_method: oracle

  oracle:
    allow:
      # OCID of the tenancy to allow instances to join from. Required.
      - tenancy: "ocid1.tenancy.oc1..<unique_ID>"
        # (Optional) OCIDs of compartments to allow instances to join from. Only the direct parent
        # compartment applies; i.e. nested compartments are not taken into account.
        # If empty, instances can join from any compartment in the tenancy.
        parent_compartments: ["ocid1.compartment.oc1..<unique_ID>"]
        # (Optional) Regions to allow instances to join from. Both full names ("us-phoenix-1")
        # and abbreviations ("phx") are allowed. If empty, instances can join from any region.
        regions: ["example-region"]
        # (Optional) OCIDs of specific compute instances that should be allowed to join.
        # If empty, any instance matching the other fields is allowed.
        # The instances field is supported in Teleport v18.4.0+.
        instances: ["ocid1.instance.oc1.<region>.<unique_ID>"]

```

---

SEE ALSO

- How to [Join Services with Oracle Cloud](https://goteleport.com/docs/installation/agents/oracle.md).

---
