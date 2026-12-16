import type { ActivityEvent, Attachment, Comment, LoupeUser, MessageAttachment, OrgInfo, Reaction, StorageAdapter, ThreadAuthor, ThreadMessage } from "./types.js";
import { attachmentKind, fileToDataUrl } from "./capture.js";

/** How often a polled list is read in full even when the incremental reads agree with the server. */
const FULL_READ_MS = 10 * 60_000;

/** An incremental read: the comments changed since the cursor, the list's total, and the next cursor. */
type CommentPage = { comments: Comment[]; total: number; cursor: string | null };

/** The server's order: newest first. Stable, so comments created in the same instant keep their order. */
const newestFirst = (rows: Comment[]): Comment[] =>
  rows.sort((a, b) => (a.createdAt < b.createdAt ? 1 : a.createdAt > b.createdAt ? -1 : 0));

/**
 * Talks to the Loupe backend. Selected automatically when `apiBase` is set in
 * init(). Sends the identity headers the backend verifies (HMAC in production).
 */
export class HttpAdapter implements StorageAdapter {
  constructor(
    private base: string,
    private user: LoupeUser,
    private userHmac?: string,
    private extraHeaders?: Record<string, string>,
    private credentials?: RequestCredentials,
  ) {
    this.base = base.replace(/\/$/, "");
  }

  private headers(): HeadersInit {
    const h: Record<string, string> = { "Content-Type": "application/json", "X-Loupe-User": this.user.id };
    if (this.userHmac) h["X-Loupe-Hmac"] = this.userHmac;
    if (this.extraHeaders) Object.assign(h, this.extraHeaders);
    return h;
  }

  /** Base fetch options shared by every request (credentials mode, if set). */
  private opts(init?: RequestInit): RequestInit {
    return this.credentials ? { credentials: this.credentials, ...init } : { ...init };
  }

  async list(projectKey: string, url: string): Promise<Comment[]> {
    return this.readComments(new URLSearchParams({ projectKey, url }), "list");
  }

  /** Every comment in the project (no page filter) — the "All" scope. */
  async listAll(projectKey: string): Promise<Comment[]> {
    return this.readComments(new URLSearchParams({ projectKey }), "listAll");
  }

  /** Per query: the list this tab holds, the server's cursor for it, and when it was last read in full. */
  private lists = new Map<string, { rows: Comment[]; cursor: string; fullAt: number }>();

  /**
   * Read a comment list, incrementally once it is known.
   *
   * The widget re-reads its lists every few seconds. The first read (and one every FULL_READ_MS) asks for the
   * whole list; the others ask only for the comments changed since the server's cursor and merge them by id.
   * The server also sends the list's total: when the merged list does not match it (a comment was deleted,
   * or arrived with an older timestamp) the list is read in full again. A backend without incremental reads
   * answers a plain array, which is used as is.
   */
  private async readComments(params: URLSearchParams, op: string): Promise<Comment[]> {
    const key = params.toString();
    const known = this.lists.get(key);
    if (known && Date.now() - known.fullAt < FULL_READ_MS) {
      const body = await this.fetchComments(params, known.cursor, op);
      if (Array.isArray(body)) return body;
      const byId = new Map(known.rows.map((c) => [c.id, c] as const));
      for (const c of body.comments) byId.set(c.id, c);
      if (byId.size === body.total) {
        const rows = newestFirst([...byId.values()]);
        this.lists.set(key, { rows, cursor: body.cursor ?? known.cursor, fullAt: known.fullAt });
        return [...rows];
      }
    }
    const body = await this.fetchComments(params, "0", op);
    if (Array.isArray(body)) return body;
    const rows = body.comments;
    if (body.cursor) this.lists.set(key, { rows, cursor: body.cursor, fullAt: Date.now() });
    else this.lists.delete(key);
    return [...rows];
  }

  private async fetchComments(params: URLSearchParams, since: string, op: string): Promise<Comment[] | CommentPage> {
    const q = new URLSearchParams(params);
    q.set("since", since);
    const res = await fetch(`${this.base}/v1/comments?${q}`, this.opts({ headers: this.headers() }));
    if (!res.ok) throw new Error(`${op} failed: ${res.status}`);
    return (await res.json()) as Comment[] | CommentPage;
  }

  /** Upload an inline data-URL asset to object storage; return its URL (or the data URL on failure). */
  private async uploadBlob(projectKey: string, data: string): Promise<string> {
    try {
      const up = await fetch(`${this.base}/v1/blobs`, this.opts({
        method: "POST",
        headers: this.headers(),
        body: JSON.stringify({ projectKey, data }),
      }));
      if (up.ok) return (await up.json()).url as string;
    } catch {
      /* fall back to inlining below */
    }
    return data;
  }

  async save(comment: Comment): Promise<Comment> {
    // Upload media to object storage first, then store only the URL — keeps the
    // comment row (and every later list/read) small. The screenshot and the recording
    // are independent uploads, so run them together rather than back to back.
    const [screenshot, recording] = await Promise.all([
      comment.screenshot?.startsWith("data:")
        ? this.uploadBlob(comment.projectKey, comment.screenshot)
        : Promise.resolve(comment.screenshot),
      comment.recording?.startsWith("data:")
        ? this.uploadBlob(comment.projectKey, comment.recording)
        : Promise.resolve(comment.recording),
    ]);
    comment = { ...comment, screenshot, recording };
    const res = await fetch(`${this.base}/v1/comments`, this.opts({
      method: "POST",
      headers: this.headers(),
      body: JSON.stringify(comment),
    }));
    if (!res.ok) throw new Error(`save failed: ${res.status}`);
    return (await res.json()) as Comment;
  }

  /** Persist one reporter-attached file to object storage and describe it. */
  async upload(projectKey: string, file: File): Promise<Attachment> {
    const data = await fileToDataUrl(file);
    return {
      url: await this.uploadBlob(projectKey, data),
      name: file.name,
      mime: file.type || undefined,
      kind: attachmentKind(file.type),
      size: file.size,
    };
  }

  /** Replies on a thread. The comment's own body is message #1, not returned here. */
  async listMessages(threadId: string): Promise<ThreadMessage[]> {
    const res = await fetch(`${this.base}/v1/comments/${encodeURIComponent(threadId)}/messages`, this.opts({ headers: this.headers() }));
    if (!res.ok) throw new Error(`listMessages failed: ${res.status}`);
    return (await res.json()) as ThreadMessage[];
  }

  async addMessage(
    threadId: string,
    message: { author: ThreadAuthor; body: string; attachments?: MessageAttachment[] },
  ): Promise<ThreadMessage & { mentions?: string[]; unknownMentions?: string[] }> {
    const res = await fetch(`${this.base}/v1/comments/${encodeURIComponent(threadId)}/messages`, this.opts({
      method: "POST",
      headers: this.headers(),
      body: JSON.stringify(message),
    }));
    if (!res.ok) throw new Error(`addMessage failed: ${res.status}`);
    return (await res.json()) as ThreadMessage & { mentions?: string[]; unknownMentions?: string[] };
  }

  async listReactions(threadId: string): Promise<Reaction[]> {
    // Thread-level, not per message: a thread's reactions are one small set and the
    // client aggregates them, so this is one request rather than one per reply.
    const res = await fetch(`${this.base}/v1/comments/${encodeURIComponent(threadId)}/reactions`, this.opts({ headers: this.headers() }));
    // A 404 means the thread is gone, which for its reactions means there are none.
    if (res.status === 404) return [];
    if (!res.ok) throw new Error(`listReactions failed: ${res.status}`);
    return ((await res.json()) as { reactions: Reaction[] }).reactions;
  }

  async toggleReaction(input: { threadId: string; messageId: string; emoji: string; userId: string; userName?: string }): Promise<Reaction[]> {
    const res = await fetch(
      `${this.base}/v1/comments/${encodeURIComponent(input.threadId)}/messages/${encodeURIComponent(input.messageId)}/reactions`,
      this.opts({
        method: "POST",
        headers: this.headers(),
        body: JSON.stringify({ emoji: input.emoji, userId: input.userId, userName: input.userName }),
      }),
    );
    if (!res.ok) throw new Error(`toggleReaction failed: ${res.status}`);
    return ((await res.json()) as { reactions: Reaction[] }).reactions;
  }

  /** Everyone who has taken part in this project, for mention resolution. */
  async listPeople(projectKey: string): Promise<{ id: string; name: string; email?: string }[]> {
    const q = new URLSearchParams({ projectKey });
    const res = await fetch(`${this.base}/v1/people?${q}`, this.opts({ headers: this.headers() }));
    if (!res.ok) throw new Error(`listPeople failed: ${res.status}`);
    return (await res.json()) as { id: string; name: string; email?: string }[];
  }

  async listNotifications(projectKey: string, recipient: string): Promise<any[]> {
    const q = new URLSearchParams({ projectKey, recipient });
    const res = await fetch(`${this.base}/v1/notifications?${q}`, this.opts({ headers: this.headers() }));
    if (!res.ok) throw new Error(`listNotifications failed: ${res.status}`);
    return ((await res.json()) as { notifications: any[] }).notifications;
  }

  async markNotificationsRead(projectKey: string, recipient: string, id?: string): Promise<void> {
    await fetch(`${this.base}/v1/notifications/read`, this.opts({
      method: "POST",
      headers: this.headers(),
      body: JSON.stringify({ projectKey, recipient, id }),
    }));
  }

  async update(id: string, patch: Partial<Comment>): Promise<void> {
    const res = await fetch(`${this.base}/v1/comments/${encodeURIComponent(id)}`, this.opts({
      method: "PATCH",
      headers: this.headers(),
      body: JSON.stringify(patch),
    }));
    if (!res.ok) throw new Error(`update failed: ${res.status}`);
  }

  /** The organization, read through the host app. A 404 means the backend has no such endpoint. */
  async getOrg(): Promise<OrgInfo | null> {
    const res = await fetch(`${this.base}/v1/org`, this.opts({ headers: this.headers() }));
    if (res.status === 404) return null;
    if (!res.ok) throw new Error(`getOrg failed: ${res.status}`);
    // Check the shape: a proxy's JSON or some other endpoint's answer is not an organization.
    const body = (await res.json()) as OrgInfo;
    if (!body || typeof body !== "object" || !body.project || !Array.isArray(body.projects)) {
      throw new Error("getOrg: the answer was not an organization");
    }
    return body;
  }

  /** The server's activity feed. A 404 means the backend keeps none. */
  async listActivity(projectKey: string, since?: string): Promise<ActivityEvent[] | null> {
    const q = new URLSearchParams({ projectKey });
    if (since) q.set("since", since);
    const res = await fetch(`${this.base}/v1/activity?${q}`, this.opts({ headers: this.headers() }));
    if (res.status === 404) return null;
    if (!res.ok) throw new Error(`listActivity failed: ${res.status}`);
    const body = await res.json();
    if (!Array.isArray(body)) throw new Error("listActivity: the answer was not a list");
    return body as ActivityEvent[];
  }

  async remove(id: string): Promise<void> {
    const res = await fetch(`${this.base}/v1/comments/${encodeURIComponent(id)}`, this.opts({
      method: "DELETE",
      headers: this.headers(),
    }));
    if (!res.ok && res.status !== 404) throw new Error(`remove failed: ${res.status}`);
  }
}
