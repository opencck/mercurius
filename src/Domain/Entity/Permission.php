<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Entity;

/**
 * What a role lets a member do beyond talking. The permission owner makes its holder an owner of the agent and
 * gives every other permission.
 *
 * spec: brief/members.md#свои-роли
 */
enum Permission: string {
    /** an owner of the agent: every permission, the roles and their permissions */
    case Owner = 'owner';
    /** installs, sets up and removes MCP servers */
    case Mcp = 'mcp';
    /** the role may be given tools */
    case Tools = 'tools';
    /** skills in the context and their files */
    case Skills = 'skills';
    /** the context of a project */
    case Projects = 'projects';
    /** own secrets in the vault */
    case Secrets = 'secrets';
    /** pairs: decides on the cards of visitors, whether they are let in */
    case Pair = 'pair';
    /** sees the members and changes their role and settings, but not the owner's or their own */
    case Members = 'members';
    /** publishes to channels on behalf of the agent */
    case Publish = 'publish';
    /** own mailboxes: reading and sending mail through them */
    case Mail = 'mail';
    /** reports and traces, without the private chats of others */
    case Reports = 'reports';
    /** sees the network of agents: the peers, the live connections, how to reach them — not tokens, not keys */
    case Peers = 'peers';
    /** asks the owner to give models to the members of A2A, take them back, set aliases, limits and names; each change is the owner's card */
    case Share = 'share';
    /** connects machines of their own — computers and servers running the client — and works on them */
    case Machines = 'machines';
    /** chooses the model and the thinking effort of a chat instead of the automatic choice */
    case Models = 'models';
}
