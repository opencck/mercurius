-- An outbound peer someone else answered for: it gets no token of its entrance until an agent owner pairs with it again.
-- spec: brief/network.md#приостановка-соседа
ALTER TABLE outbound_peers
    ADD COLUMN IF NOT EXISTS suspended_at timestamptz,
    ADD COLUMN IF NOT EXISTS suspended_reason text;
