import Pusher, { type ChannelAuthorizationHandler } from "pusher-js";
import { z } from "zod";
import { ensureCsrf, readXsrfToken, signalUnauthorized } from "../api/http";

/**
 * Reverb client for the private `office` channel (docs/PROTOCOLS.md "Transport and trust").
 * Uses pusher-js directly: Reverb speaks the Pusher protocol, and channel authorization goes
 * through Laravel's `/broadcasting/auth` with the session cookie (proxied by Vite in development).
 */

const envSchema = z.object({
    VITE_REVERB_APP_KEY: z.string().min(1),
    VITE_REVERB_HOST: z.string().min(1),
    VITE_REVERB_PORT: z.coerce.number().int().positive(),
    VITE_REVERB_SCHEME: z.enum(["http", "https"]),
});

export interface ReverbConfig {
    key: string;
    host: string;
    port: number;
    tls: boolean;
}

/** The public Reverb settings, or null when the build has none (the UI then says so). */
export function reverbConfig(
    env: Record<string, unknown> = import.meta.env,
): ReverbConfig | null {
    const parsed = envSchema.safeParse(env);
    if (!parsed.success) return null;
    const e = parsed.data;
    return {
        key: e.VITE_REVERB_APP_KEY,
        host: e.VITE_REVERB_HOST,
        port: e.VITE_REVERB_PORT,
        tls: e.VITE_REVERB_SCHEME === "https",
    };
}

const authResponseSchema = z.object({
    auth: z.string(),
    channel_data: z.string().optional(),
});

async function postAuth(
    socketId: string,
    channelName: string,
): Promise<Response> {
    return fetch("/broadcasting/auth", {
        method: "POST",
        credentials: "same-origin",
        headers: {
            "content-type": "application/json",
            accept: "application/json",
            "x-xsrf-token": readXsrfToken() ?? "",
        },
        body: JSON.stringify({
            socket_id: socketId,
            channel_name: channelName,
        }),
    });
}

/**
 * Channel authorization. A 419 (stale CSRF token) refreshes the cookie and retries once; a 401
 * means the session ended, which signals the auth provider to return to the login page.
 */
export async function authorizeChannel(
    socketId: string,
    channelName: string,
): Promise<z.infer<typeof authResponseSchema>> {
    await ensureCsrf();
    let res = await postAuth(socketId, channelName);
    if (res.status === 419) {
        await ensureCsrf(true);
        res = await postAuth(socketId, channelName);
    }
    if (res.status === 401) {
        signalUnauthorized();
        throw new ChannelAuthError(401, "the session ended");
    }
    if (!res.ok)
        throw new ChannelAuthError(
            res.status,
            `channel authorization failed (${res.status})`,
        );
    const body = authResponseSchema.safeParse(await res.json());
    if (!body.success)
        throw new ChannelAuthError(
            res.status,
            "channel authorization returned an unexpected body",
        );
    return body.data;
}

export class ChannelAuthError extends Error {
    readonly status: number;
    constructor(status: number, message: string) {
        super(message);
        this.name = "ChannelAuthError";
        this.status = status;
    }
}

const authorize: ChannelAuthorizationHandler = (
    { socketId, channelName },
    callback,
) => {
    authorizeChannel(socketId, channelName).then(
        (data) => callback(null, data),
        (err: unknown) =>
            callback(
                err instanceof Error
                    ? err
                    : new Error("channel authorization failed"),
                null,
            ),
    );
};

export interface OfficeChannelHandlers {
    /** Raw message; the caller validates it. */
    onEvent: (raw: unknown) => void;
    /** Fired on the first subscription and again after every reconnect re-subscribes. */
    onSubscribed: () => void;
    /** The socket left the connected state; live delivery has stopped until the next subscribe. */
    onLost: () => void;
    /** Authorization was refused (for example the session ended). */
    onAuthFailed: (status: string) => void;
}

export function connectOfficeChannel(
    config: ReverbConfig,
    handlers: OfficeChannelHandlers,
): () => void {
    return connectPrivateChannel(config, "office", "office.event", handlers);
}

/**
 * One private channel (`private-<name>`) on its own socket, authorized through
 * `/broadcasting/auth`, with `event` passed to `onEvent` unvalidated.
 */
export function connectPrivateChannel(
    config: ReverbConfig,
    name: string,
    event: string,
    handlers: OfficeChannelHandlers,
): () => void {
    const pusher = new Pusher(config.key, {
        cluster: "",
        wsHost: config.host,
        wsPort: config.port,
        wssPort: config.port,
        forceTLS: config.tls,
        enabledTransports: config.tls ? ["wss"] : ["ws"],
        disableStats: true,
        channelAuthorization: { customHandler: authorize },
    });

    pusher.connection.bind(
        "state_change",
        (change: { previous: string; current: string }) => {
            if (
                change.previous === "connected" &&
                change.current !== "connected"
            )
                handlers.onLost();
        },
    );

    const channelName = `private-${name}`;
    const channel = pusher.subscribe(channelName);
    channel.bind("pusher:subscription_succeeded", () =>
        handlers.onSubscribed(),
    );
    channel.bind(
        "pusher:subscription_error",
        (error: { status?: number } | undefined) =>
            handlers.onAuthFailed(String(error?.status ?? "unknown")),
    );
    channel.bind(event, (data: unknown) => handlers.onEvent(data));

    return () => {
        channel.unbind_all();
        pusher.unsubscribe(channelName);
        pusher.disconnect();
    };
}
