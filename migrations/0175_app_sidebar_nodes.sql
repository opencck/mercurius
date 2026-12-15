-- The open nodes of the list of chats of a member in the client app: which projects and archives the member unfolded
-- on the left of the chat view, the same on every device. Only the member's explicit choices are kept, as JSON
-- `{"project:3": true, "none": false}`; a node without one takes its default. The server bounds and checks it.
-- spec: brief/client-app.md#вид-чат
CREATE TABLE IF NOT EXISTS app_sidebar_nodes (
    member_id bigint PRIMARY KEY REFERENCES members (id) ON DELETE CASCADE,
    nodes text NOT NULL,
    version bigint NOT NULL DEFAULT 1,
    updated_at timestamptz NOT NULL DEFAULT now()
);
