import {
    Application,
    Container,
    Graphics,
    Sprite,
    type Texture,
} from "pixi.js";
import { gestureAt, identitySeed } from "../atmosphere";
import type { RoleState } from "../../api/schemas";
import {
    ART,
    anchorOf,
    type CharacterPose,
    characterSvg,
    DEPARTMENT_HEX,
    departmentHex,
    fill,
    lookOf,
    muted,
    PROPS,
    THUMBS,
    type ThumbKey,
} from "../art";
import {
    deskOf,
    deskPoint,
    type FurnitureKind,
    HUMAN_KEYS,
    type HumanKey,
    humanDeskPoint,
    iso,
    ownerDeskPoint,
    propPoint,
    ROLE_DEPARTMENT,
    ROLE_PROPS,
    ROLE_SEATS,
    STAGE_H,
    STAGE_W,
    STATION_ORDER,
    STATIONS,
    seatPoint,
    type StationId,
} from "../layout";
import { dossierAt, OFFICE_MOVE_MS, OFFICE_TRANSITION_MS } from "../motion";
import type { Transition } from "../officeReducer";
import {
    anchorPoint,
    humanAnchor,
    pointAlong,
    route,
    seatAnchor,
} from "../paths";
import { type Packed, packSvgs, rasterizeSingle } from "./atlas";

/**
 * The PixiJS layer. It only draws what it is given: the scene derived by the office reducer (role
 * states, anchors, humans, thumbnails, open consultations) and the queued transitions.
 * Decorative atmosphere is a separate layer; it never decides a business state:
 *
 * - The application is created with `autoStart: false`; the ticker runs only while a transition
 *   is playing or visible atmosphere is enabled. Otherwise a frame is rendered once per change
 *   (demand rendering).
 * - All art lives in a few atlas pages (stage/atlas.ts).
 * - Idle figures may perform decorative gestures. A role walks only inside a queued walk
 *   transition, which only a persisted event creates.
 * - With reduced motion, a transition is reported done at once and the final state is drawn.
 */

export interface StageRole {
    key: string;
    department: string;
    state: RoleState;
    /** Last persisted state revision; a new job resets the observed-work fidget clock. */
    sinceSeq?: number | null;
    /** Blocked only by the AI pause: drawn in the still idle pose, not the error pose. */
    paused?: boolean;
    /** Anchor the figure stands at (paths.ts); its own seat when omitted. */
    anchor?: string;
    /** In an open review: drawn with the clipboard and magnifier. */
    reviewing?: boolean;
}
export interface StageHuman {
    key: HumanKey;
    state: "idle" | "working";
}
export interface StageScene {
    roles: StageRole[];
    humans?: StageHuman[];
    /** Role key to the thumbnail on its desk screen. */
    thumbs?: Record<string, ThumbKey>;
    /** Open consultations, drawn as a dashed question line between two desks. */
    consultations?: { id: string; from: string; to: string }[];
    /** An approval is pending: the owner's tray is lit. */
    ownerLit?: boolean;
}

export interface TransitionCallbacks {
    started: (id: string) => void;
    done: (id: string) => void;
}

const FURNITURE_ART: Record<FurnitureKind, keyof typeof ART> = {
    desk: "desk",
    director_desk: "directorDesk",
    review_table: "reviewTable",
    owner_desk: "ownerDesk",
    chair: "chair",
    camera_cart: "cameraCart",
    edit_bay: "editBay",
};
const LIT_ART: Partial<Record<FurnitureKind, keyof typeof ART>> = {
    desk: "deskLit",
    director_desk: "directorDeskLit",
};

/** Every pose shares one viewBox, so one anchor. */
const CHAR_ANCHOR = anchorOf(ART.characterIdle);
const HUMAN_HUE = DEPARTMENT_HEX.Production ?? "#F5A524";
const WALK_FRAME_MS = 140;

function poseOf(role: StageRole): { pose: CharacterPose; calm: boolean } {
    // Queued, failed and paused roles are not working: they keep the idle pose; DOM overlays carry the detail.
    const paused = role.paused === true;
    if (role.reviewing)
        return { pose: "reviewing", calm: role.state === "idle" };
    if (role.state === "working") return { pose: "working", calm: false };
    if (role.state === "blocked")
        return paused
            ? { pose: "idle", calm: true }
            : { pose: "blocked", calm: false };
    return { pose: "idle", calm: true };
}

const textureId = (
    fig: string,
    hue: string,
    pose: CharacterPose,
    calm: boolean,
) => `char:${fig}:${hue}:${pose}:${calm ? 1 : 0}`;

interface FigureSprite {
    key: string;
    human: boolean;
    hue: string;
    body: Sprite;
    plate: Sprite | null;
    /** What the sprite shows now, so an unchanged figure is not touched. */
    shown: string | null;
    at: { x: number; y: number };
}

interface Playing {
    transition: Transition;
    startedAt: number;
    duration: number;
    /** Walk: the route of each mover. */
    walks?: { key: string; points: { x: number; y: number }[] }[];
    from?: { x: number; y: number };
    to?: { x: number; y: number };
}

export class OfficeRenderer {
    private readonly app: Application;
    private readonly world = new Container();
    private readonly scene = new Container();
    private readonly fx = new Graphics();
    private readonly lines = new Graphics();
    private readonly ambience = new Graphics();
    private atmosphereEnabled = false;
    private inView = true;
    private intersection: IntersectionObserver | null = null;
    private catLovedUntil = 0;
    private readonly workingSince = new Map<string, number>();
    private readonly workingRevision = new Map<
        string,
        number | null | undefined
    >();
    private readonly atmosphereEpoch = performance.now();
    private readonly visibilityChanged = () => this.updateTicker();
    private tex = new Map<string, Packed>();
    private floorTexture: Texture | null = null;
    private readonly figures = new Map<string, FigureSprite>();
    private readonly lit = new Map<string, Sprite>();
    private readonly thumbSprites = new Map<string, Sprite>();
    private ownerLit: Sprite | null = null;
    private dossier: Sprite | null = null;
    private sceneState: StageScene = { roles: [] };
    private loadingHues = new Set<string>();
    private playing: Playing | null = null;
    private queue: Transition[] = [];
    private callbacks: TransitionCallbacks | null = null;
    private reducedMotion = false;
    private destroyed = false;
    private ticking = false;
    private baseResolution = 1;
    private width = 1;
    private height = 1;
    private zoom = 1;
    private readonly sources: { destroy: () => void }[] = [];

    private constructor(app: Application) {
        this.app = app;
        this.scene.sortableChildren = true;
        this.world.addChild(this.scene);
        this.fx.zIndex = 9_000;
        this.lines.zIndex = 8_999;
        this.scene.addChild(this.lines);
        this.scene.addChild(this.fx);
        this.ambience.zIndex = 9001;
        this.scene.addChild(this.ambience);
        this.app.ticker.maxFPS = 30;
        document.addEventListener("visibilitychange", this.visibilityChanged);
        app.stage.addChild(this.world);
    }

    static async create(
        host: HTMLElement,
        width: number,
        height: number,
    ): Promise<OfficeRenderer> {
        const app = new Application();
        const resolution = Math.min(2, window.devicePixelRatio || 1);
        await app.init({
            width: Math.max(1, width),
            height: Math.max(1, height),
            backgroundAlpha: 0,
            antialias: true,
            autoDensity: true,
            resolution,
            autoStart: false,
            preference: "webgl",
        });
        app.ticker.stop();
        app.canvas.setAttribute("aria-hidden", "true");
        app.canvas.style.display = "block";
        app.canvas.style.width = "100%";
        app.canvas.style.height = "100%";
        host.appendChild(app.canvas);
        const renderer = new OfficeRenderer(app);
        renderer.baseResolution = resolution;
        renderer.resize(width, height);
        if (typeof IntersectionObserver !== "undefined") {
            renderer.intersection = new IntersectionObserver((entries) => {
                renderer.inView = entries.some((entry) => entry.isIntersecting);
                renderer.updateTicker();
            });
            renderer.intersection.observe(host);
        }
        try {
            await renderer.build();
        } catch (err) {
            // A failed rasterization must not leave a WebGL context and a canvas behind.
            renderer.destroy();
            throw err;
        }
        return renderer;
    }

    private t(id: string): Packed | undefined {
        return this.tex.get(id);
    }

    private sprite(id: string, svg: string): Sprite {
        const packed = this.t(id);
        const sprite = new Sprite(packed?.texture);
        const a = anchorOf(svg);
        sprite.anchor.set(a.x, a.y);
        return sprite;
    }

    private characterBatch(
        fig: string,
        hue: string,
        poses: CharacterPose[],
        into: Map<string, string>,
    ) {
        const look = lookOf(fig);
        for (const pose of poses)
            for (const calm of pose === "idle" ? [true] : [true, false]) {
                // Working and blocked are never calm; walking, reviewing and celebrating are either.
                if ((pose === "working" || pose === "blocked") && calm)
                    continue;
                into.set(
                    textureId(fig, hue, pose, calm),
                    characterSvg(pose, hue, look, calm),
                );
            }
    }

    private async build(): Promise<void> {
        this.floorTexture = await rasterizeSingle(ART.floor);
        const floor = new Sprite(this.floorTexture);
        floor.zIndex = -1;
        this.scene.addChild(floor);

        const batch = new Map<string, string>();
        const hues = new Set<string>([
            ...Object.values(DEPARTMENT_HEX),
            departmentHex(""),
        ]);
        const furnitureSvg = new Map<string, string>();
        for (const id of STATION_ORDER) {
            const station = STATIONS[id];
            for (const piece of station.furniture) {
                const art = FURNITURE_ART[piece.kind];
                const key = `art:${art}:${station.hue}`;
                if (!furnitureSvg.has(key)) {
                    const svg = fill(ART[art], { hue: muted(station.hue) });
                    furnitureSvg.set(key, svg);
                    batch.set(key, svg);
                }
                const litArt = LIT_ART[piece.kind];
                if (litArt) batch.set(`art:${litArt}`, ART[litArt]);
            }
        }
        batch.set("art:ownerDeskLit", ART.ownerDeskLit);
        batch.set("art:humanPlate", ART.humanPlate);
        for (const [k, svg] of Object.entries(THUMBS))
            batch.set(`thumb:${k}`, svg);
        for (const [k, svg] of Object.entries(PROPS))
            batch.set(`prop:${k}`, svg);
        for (const hue of hues)
            batch.set(`dossier:${hue}`, fill(ART.dossier, { hue: muted(hue) }));
        // Essential poses of every seat, so the first snapshot draws at once; the rest follows.
        const rest = new Map<string, string>();
        const essential: CharacterPose[] = ["idle", "working", "blocked"];
        const others: CharacterPose[] = [
            "reviewing",
            "walkingA",
            "walkingB",
            "celebrating",
            "coffee",
            "stretch",
            "ponder",
            "frustrated",
            "typingA",
            "typingB",
        ];
        for (const key of Object.keys(ROLE_SEATS)) {
            const hue = departmentHex(ROLE_DEPARTMENT[key] ?? "");
            this.characterBatch(key, hue, essential, batch);
            this.characterBatch(key, hue, others, rest);
        }
        for (const key of HUMAN_KEYS) {
            this.characterBatch(key, HUMAN_HUE, essential, batch);
            this.characterBatch(key, HUMAN_HUE, others, rest);
        }

        const packed = await packSvgs(batch);
        this.addPacked(packed);
        if (this.destroyed) return;

        for (const id of STATION_ORDER) {
            const station = STATIONS[id];
            for (const [index, piece] of station.furniture.entries()) {
                const art = FURNITURE_ART[piece.kind];
                const svg = furnitureSvg.get(`art:${art}:${station.hue}`) ?? "";
                const sprite = this.sprite(`art:${art}:${station.hue}`, svg);
                const p = iso(piece.at[0], piece.at[1]);
                sprite.position.set(p.x, p.y);
                sprite.zIndex = p.y;
                this.scene.addChild(sprite);
                const litArt = LIT_ART[piece.kind];
                if (litArt) {
                    const glow = this.sprite(`art:${litArt}`, ART[litArt]);
                    glow.position.set(p.x, p.y);
                    glow.zIndex = p.y + 0.5;
                    glow.visible = false;
                    this.scene.addChild(glow);
                    this.lit.set(litKey(id, index), glow);
                }
            }
        }
        const owner = STATIONS.owner_desk.furniture.find(
            (f) => f.kind === "owner_desk",
        );
        if (owner) {
            const p = iso(owner.at[0], owner.at[1]);
            const glow = this.sprite("art:ownerDeskLit", ART.ownerDeskLit);
            glow.position.set(p.x, p.y);
            glow.zIndex = p.y + 0.5;
            glow.visible = false;
            this.scene.addChild(glow);
            this.ownerLit = glow;
        }

        // Identity props, one per seated role, on the desk top in front of the character.
        for (const [role, prop] of Object.entries(ROLE_PROPS)) {
            const at = propPoint(role);
            if (!at) continue;
            const sprite = this.sprite(`prop:${prop}`, PROPS[prop]);
            sprite.position.set(at.x, at.y);
            const desk = deskOf(role);
            const deskY = desk
                ? iso(desk.furniture.at[0], desk.furniture.at[1]).y
                : at.y;
            sprite.zIndex = deskY + 0.6;
            this.scene.addChild(sprite);
        }

        // Desk-screen thumbnails: one sprite per seated role, hidden until an artifact event.
        for (const role of Object.keys(ROLE_SEATS)) {
            const desk = deskOf(role);
            if (!desk || desk.furniture.kind !== "desk") continue;
            const p = iso(desk.furniture.at[0], desk.furniture.at[1]);
            const sprite = this.sprite("thumb:other", THUMBS.other);
            sprite.position.set(p.x, p.y);
            sprite.zIndex = p.y + 0.55;
            sprite.visible = false;
            this.scene.addChild(sprite);
            this.thumbSprites.set(role, sprite);
        }

        this.dossier = this.sprite(
            `dossier:${departmentHex("")}`,
            fill(ART.dossier, { hue: "#000000" }),
        );
        this.dossier.visible = false;
        this.dossier.zIndex = 10_000;
        this.scene.addChild(this.dossier);
        this.applyScene();
        this.render();
        // Walking, reviewing and celebrating poses are packed after the first frame.
        void packSvgs(rest)
            .then((more) => {
                if (this.destroyed) {
                    for (const s of more.sources) s.destroy();
                    return;
                }
                this.addPacked(more);
                this.applyScene();
                this.render();
            })
            .catch(() => undefined);
    }

    private addPacked(p: {
        textures: Map<string, Packed>;
        sources: { destroy: () => void }[];
    }) {
        for (const [id, t] of p.textures) this.tex.set(id, t);
        this.sources.push(...p.sources);
    }

    /** Rasterizes a figure's poses for a hue the pre-render did not know (a role in another department). */
    private ensureHue(fig: string, hue: string) {
        const id = `${fig}:${hue}`;
        if (
            this.loadingHues.has(id) ||
            this.t(textureId(fig, hue, "idle", true))
        )
            return;
        this.loadingHues.add(id);
        const batch = new Map<string, string>();
        this.characterBatch(
            fig,
            hue,
            [
                "idle",
                "working",
                "blocked",
                "reviewing",
                "walkingA",
                "walkingB",
                "celebrating",
                "coffee",
                "stretch",
                "ponder",
                "frustrated",
                "typingA",
                "typingB",
            ],
            batch,
        );
        void packSvgs(batch)
            .then((more) => {
                if (this.destroyed) {
                    for (const s of more.sources) s.destroy();
                    return;
                }
                this.addPacked(more);
                this.applyScene();
                this.render();
            })
            .catch(() => undefined);
    }

    resize(width: number, height: number): void {
        if (this.destroyed) return;
        this.width = Math.max(1, Math.round(width));
        this.height = Math.max(1, Math.round(height));
        this.app.renderer.resize(
            this.width,
            this.height,
            this.baseResolution * this.zoom,
        );
        this.world.scale.set(
            Math.min(this.width / STAGE_W, this.height / STAGE_H),
        );
        this.render();
    }

    /**
     * Zoom is applied by the page (a CSS transform); the renderer only raises its resolution so the
     * art stays sharp at 2×. Called when the zoom settles, not per frame.
     */
    setZoom(zoom: number): void {
        if (this.destroyed) return;
        const next = Math.max(1, Math.min(3, zoom));
        if (next === this.zoom) return;
        this.zoom = next;
        this.resize(this.width, this.height);
    }

    /** Draws a scene. Called on every reducer change; renders one frame. */
    setScene(scene: StageScene): void {
        if (this.destroyed) return;
        this.sceneState = scene;
        this.applyScene();
        this.render();
    }

    /** Role states only (kept for callers that have nothing else to draw). */
    setRoles(roles: StageRole[]): void {
        this.setScene({ ...this.sceneState, roles });
    }

    /** The anchor a figure is drawn at right now: held at the walk's start while a walk is queued for it. */
    private standingAnchor(key: string, target: string): string {
        for (const t of this.queue)
            if (t.kind === "walk") {
                const move = t.moves.find((m) => m.role === key);
                if (move) return move.from;
            }
        return target;
    }

    private figureFor(
        key: string,
        human: boolean,
        hue: string,
    ): FigureSprite | null {
        let fig = this.figures.get(key);
        if (fig) {
            fig.hue = hue;
            return fig;
        }
        const body = new Sprite();
        this.scene.addChild(body);
        let plate: Sprite | null = null;
        if (human) {
            plate = this.sprite("art:humanPlate", ART.humanPlate);
            this.scene.addChild(plate);
        }
        fig = { key, human, hue, body, plate, shown: null, at: { x: 0, y: 0 } };
        this.figures.set(key, fig);
        return fig;
    }

    private place(fig: FigureSprite, x: number, y: number) {
        fig.at = { x, y };
        fig.body.position.set(x, y);
        fig.body.zIndex = y;
        if (fig.plate) {
            fig.plate.position.set(x, y);
            fig.plate.zIndex = y - 1;
        }
    }

    private show(
        fig: FigureSprite,
        pose: CharacterPose,
        calm: boolean,
        flip = false,
    ) {
        const id = textureId(fig.key, fig.hue, pose, calm);
        const packed =
            this.t(id) ??
            this.t(
                textureId(fig.key, fig.hue, calm ? "idle" : "working", calm),
            );
        if (!this.t(id)) this.ensureHue(fig.key, fig.hue);
        const mark = `${id}|${flip ? 1 : 0}`;
        if (!packed || fig.shown === mark) return;
        fig.body.texture = packed.texture;
        fig.body.anchor.set(CHAR_ANCHOR.x, CHAR_ANCHOR.y);
        fig.body.scale.x = flip ? -1 : 1;
        fig.shown = mark;
    }

    private applyScene(): void {
        if (this.destroyed || !this.dossier) return;
        const scene = this.sceneState;
        const litDesks = new Set<string>();
        const walking = new Set(this.playing?.walks?.map((w) => w.key) ?? []);
        for (const role of scene.roles) {
            if (!ROLE_SEATS[role.key]) continue;
            const hue = departmentHex(role.department);
            const fig = this.figureFor(role.key, false, hue);
            if (!fig) continue;
            if (!walking.has(role.key)) {
                fig.body.rotation = 0;
                const anchor = this.standingAnchor(
                    role.key,
                    role.anchor ?? seatAnchor(role.key),
                );
                const at = anchorPoint(anchor) ?? seatPoint(role.key);
                if (at) this.place(fig, at.x, at.y);
                const { pose, calm } = poseOf(role);
                this.show(fig, pose, calm);
            }
            if (role.state === "working") {
                const desk = deskOf(role.key);
                if (desk) litDesks.add(litKey(desk.station, desk.index));
            }
        }
        for (const human of scene.humans ?? []) {
            const fig = this.figureFor(human.key, true, HUMAN_HUE);
            if (!fig) continue;
            const at = anchorPoint(humanAnchor(human.key));
            if (at && !this.celebrating(human.key)) this.place(fig, at.x, at.y);
            this.show(
                fig,
                human.state === "working" ? "working" : "idle",
                human.state !== "working",
            );
        }
        for (const [key, glow] of this.lit) glow.visible = litDesks.has(key);
        if (this.ownerLit) this.ownerLit.visible = scene.ownerLit === true;
        for (const [role, sprite] of this.thumbSprites) {
            const kind = scene.thumbs?.[role];
            const packed = kind ? this.t(`thumb:${kind}`) : undefined;
            sprite.visible = Boolean(kind && packed);
            if (kind && packed) sprite.texture = packed.texture;
        }
        this.drawLines();
    }

    private celebrating(key: string): boolean {
        const t = this.playing?.transition;
        return (
            t?.kind === "celebrate" &&
            (t.roles.includes(key) || t.humans.includes(key as HumanKey))
        );
    }

    /** Open consultations: a dashed question line between the two desks, drawn from state. */
    private drawLines(): void {
        const g = this.lines;
        g.clear();
        for (const c of this.sceneState.consultations ?? []) {
            const a = deskPoint(c.from);
            const b = deskPoint(c.to);
            if (!a || !b) continue;
            dashed(g, a, b, 1);
            g.circle((a.x + b.x) / 2, (a.y + b.y) / 2, 2.5).fill({
                color: 0xc9d2d8,
                alpha: 0.8,
            });
        }
    }

    setReducedMotion(reduced: boolean): void {
        this.reducedMotion = reduced;
        if (reduced && this.playing) this.finish();
        this.updateTicker();
    }

    /**
     * The reducer's queue. Plays the head; reports start and done. Transitions already playing or
     * no longer queued are left alone.
     */
    setTransitions(
        transitions: Transition[],
        callbacks: TransitionCallbacks,
    ): void {
        this.callbacks = callbacks;
        this.queue = transitions;
        if (
            this.playing &&
            !transitions.some((t) => t.id === this.playing?.transition.id)
        ) {
            this.playing = null;
            this.endEffects();
            this.applyScene();
        }
        this.next();
    }

    private endEffects(): void {
        if (this.dossier) this.dossier.visible = false;
        this.fx.clear();
    }

    private next(): void {
        if (this.destroyed || this.playing) return;
        const head = this.queue[0];
        if (!head) {
            this.updateTicker();
            return;
        }
        this.callbacks?.started(head.id);
        const plan = this.plan(head);
        if (!plan || this.reducedMotion || !this.dossier) {
            // Reduced motion (or nothing to draw): instant state change, no movement.
            this.queue = this.queue.slice(1);
            this.callbacks?.done(head.id);
            this.applyScene();
            this.render();
            return;
        }
        this.playing = plan;
        if (plan.from) {
            const hueKey =
                head.kind === "handoff" ||
                head.kind === "approval" ||
                head.kind === "brief"
                    ? head.fromRole
                    : "";
            const sender = this.figures.get(hueKey)?.hue ?? departmentHex("");
            const paper =
                this.t(`dossier:${sender}`) ??
                this.t(`dossier:${departmentHex("")}`);
            if (paper) this.dossier.texture = paper.texture;
            this.dossier.position.set(plan.from.x, plan.from.y);
            this.dossier.visible = true;
        }
        this.startTicker();
    }

    private plan(t: Transition): Playing | null {
        const startedAt = performance.now();
        switch (t.kind) {
            case "handoff": {
                const from = deskPoint(t.fromRole);
                const to = deskPoint(t.toRole);
                return from && to
                    ? {
                          transition: t,
                          startedAt,
                          duration: OFFICE_TRANSITION_MS,
                          from,
                          to,
                      }
                    : null;
            }
            case "approval": {
                const from = deskPoint(t.fromRole);
                return from
                    ? {
                          transition: t,
                          startedAt,
                          duration: OFFICE_MOVE_MS,
                          from,
                          to: ownerDeskPoint(),
                      }
                    : null;
            }
            case "brief": {
                const from = deskPoint(t.fromRole);
                return from
                    ? {
                          transition: t,
                          startedAt,
                          duration: OFFICE_MOVE_MS,
                          from,
                          to: humanDeskPoint(t.human),
                      }
                    : null;
            }
            case "consult": {
                const from = deskPoint(t.fromRole);
                const to = deskPoint(t.toRole);
                return from && to
                    ? {
                          transition: t,
                          startedAt,
                          duration: OFFICE_MOVE_MS,
                          from,
                          to,
                      }
                    : null;
            }
            case "walk": {
                const walks = t.moves
                    .map((m) => ({ key: m.role, points: route(m.from, m.to) }))
                    .filter(
                        (w) => w.points.length > 1 && this.figures.has(w.key),
                    );
                return walks.length > 0
                    ? {
                          transition: t,
                          startedAt,
                          duration: OFFICE_MOVE_MS,
                          walks,
                      }
                    : null;
            }
            case "celebrate": {
                const known = [...t.roles, ...t.humans].filter((k) =>
                    this.figures.has(k),
                );
                return known.length > 0
                    ? { transition: t, startedAt, duration: OFFICE_MOVE_MS }
                    : null;
            }
        }
    }

    private readonly tick = () => {
        const playing = this.playing;
        if (this.atmosphereEnabled && !this.reducedMotion && !document.hidden)
            this.drawAtmosphere(performance.now());
        if (!playing) {
            this.updateTicker();
            return;
        }
        const elapsed = performance.now() - playing.startedAt;
        const p = Math.max(0, Math.min(1, elapsed / playing.duration));
        const t = playing.transition;
        if (playing.from && playing.to && this.dossier) {
            if (t.kind === "consult") {
                // The question line grows (ask) or the answer travels back (answer).
                this.fx.clear();
                const head = dossierAt(
                    playing.from,
                    playing.to,
                    elapsed,
                    playing.duration,
                );
                dashed(this.fx, playing.from, head, 1);
                this.fx
                    .circle(head.x, head.y, 3)
                    .fill({ color: 0xf2f4f7, alpha: 0.9 });
            } else {
                const pos = dossierAt(
                    playing.from,
                    playing.to,
                    elapsed,
                    playing.duration,
                );
                this.dossier.position.set(pos.x, pos.y);
            }
        }
        if (playing.walks) {
            const frame =
                Math.floor(elapsed / WALK_FRAME_MS) % 2 === 0
                    ? "walkingA"
                    : "walkingB";
            for (const w of playing.walks) {
                const fig = this.figures.get(w.key);
                if (!fig) continue;
                const role = this.sceneState.roles.find((r) => r.key === w.key);
                const pos = pointAlong(w.points, p);
                const bob = Math.abs(Math.sin(elapsed / 90)) * 2;
                this.place(fig, pos.x, pos.y - bob);
                fig.body.zIndex = pos.y;
                this.show(
                    fig,
                    frame,
                    role ? role.state === "idle" : true,
                    pos.dx < 0,
                );
            }
        }
        if (t.kind === "celebrate") {
            const hop = Math.abs(Math.sin(p * Math.PI * 3)) * 6 * (1 - p * 0.3);
            for (const key of [...t.roles, ...t.humans]) {
                const fig = this.figures.get(key);
                if (!fig) continue;
                const base = fig.human
                    ? anchorPoint(humanAnchor(key as HumanKey))
                    : anchorPoint(this.anchorOfScene(key));
                if (base) this.place(fig, base.x, base.y - hop);
                const role = this.sceneState.roles.find((r) => r.key === key);
                this.show(
                    fig,
                    "celebrating",
                    role ? role.state === "idle" : true,
                );
            }
        }
        if (p >= 1) this.finish();
    };

    private anchorOfScene(key: string): string {
        return (
            this.sceneState.roles.find((r) => r.key === key)?.anchor ??
            seatAnchor(key)
        );
    }

    private finish(): void {
        const playing = this.playing;
        this.playing = null;
        this.endEffects();
        if (!playing) return;
        // Walkers and celebrants leave their transition pose: restore flips and draw the final state.
        for (const fig of this.figures.values()) {
            fig.body.scale.x = 1;
            fig.shown = null;
        }
        this.queue = this.queue.filter((t) => t.id !== playing.transition.id);
        this.applyScene();
        this.callbacks?.done(playing.transition.id);
        if (this.queue.length === 0) this.updateTicker();
        this.render();
        this.next();
    }

    /** Owner-requested cosmetic layer. Never modifies the scene or reducer state. */
    setAtmosphere(enabled: boolean): void {
        this.atmosphereEnabled = enabled;
        if (!enabled) {
            this.workingSince.clear();
            this.workingRevision.clear();
        }
        this.ambience.clear();
        this.applyScene();
        this.updateTicker();
        this.render();
    }

    petCat(): void {
        if (!this.atmosphereEnabled || this.reducedMotion) return;
        this.catLovedUntil = performance.now() + 2400;
    }

    private updateTicker(): void {
        if (this.destroyed) return;
        if (
            !document.hidden &&
            this.inView &&
            (this.playing || (this.atmosphereEnabled && !this.reducedMotion))
        )
            this.startTicker();
        else {
            this.stopTicker();
            this.workingSince.clear();
            this.workingRevision.clear();
            if (!this.playing) this.applyScene();
            this.drawAtmosphere(this.atmosphereEpoch + 12000, true);
            this.render();
        }
    }

    private drawAtmosphere(now: number, still = false): void {
        const elapsed = now - this.atmosphereEpoch;
        const g = this.ambience;
        g.clear();
        const movers = new Set(this.playing?.walks?.map((w) => w.key) ?? []);
        for (const role of still ? [] : this.sceneState.roles) {
            const fig = this.figures.get(role.key);
            if (
                !fig ||
                movers.has(role.key) ||
                role.reviewing ||
                this.celebrating(role.key)
            )
                continue;
            const at =
                anchorPoint(this.anchorOfScene(role.key)) ??
                seatPoint(role.key);
            if (!at) continue;
            if (role.state === "working") {
                if (
                    !this.workingSince.has(role.key) ||
                    this.workingRevision.get(role.key) !== role.sinceSeq
                ) {
                    this.workingSince.set(role.key, now);
                    this.workingRevision.set(role.key, role.sinceSeq);
                }
            } else {
                this.workingSince.delete(role.key);
                this.workingRevision.delete(role.key);
            }
            const gesture = gestureAt(
                role.key,
                role.state,
                elapsed,
                now - (this.workingSince.get(role.key) ?? now),
                role.paused,
            );
            const phase = elapsed / 1000 + (identitySeed(role.key) % 100);
            this.place(fig, at.x, at.y);
            const idle = role.state === "idle";
            this.show(
                fig,
                gesture === "rest" ? poseOf(role).pose : gesture,
                idle || role.paused === true,
            );
            fig.body.rotation =
                gesture === "frustrated"
                    ? Math.sin(phase * 8) * 0.035
                    : Math.sin(phase * 0.8) * 0.012;
            fig.body.position.y =
                at.y -
                (gesture === "stretch"
                    ? Math.max(0, Math.sin(phase * 2)) * 1.5
                    : Math.sin(phase * 1.4) * 0.35);
            if (gesture === "coffee") {
                for (let i = 0; i < 2; i++) {
                    const lift = (elapsed / 450 + i * 4) % 10;
                    g.circle(
                        at.x + 4 + Math.sin(phase + i),
                        at.y - 40 - lift,
                        0.8,
                    ).fill({ color: 0xd8d0c2, alpha: (1 - lift / 10) * 0.6 });
                }
            }
            if (gesture === "frustrated") {
                for (const side of [-1, 1]) {
                    g.moveTo(at.x + side * 11, at.y - 43)
                        .quadraticCurveTo(
                            at.x + side * 16,
                            at.y - 47,
                            at.x + side * 12,
                            at.y - 51,
                        )
                        .stroke({ color: 0xeebf9b, width: 1.2, alpha: 0.7 });
                }
            }
            if (role.state === "working") {
                const desk = deskPoint(role.key);
                if (desk) {
                    const blink = 0.1 + (Math.sin(phase * 2) + 1) * 0.07;
                    g.ellipse(desk.x - 7, desk.y - 44, 15, 12).fill({
                        color: 0xa6e1da,
                        alpha: blink,
                    });
                    for (let i = 0; i < 3; i++)
                        g.moveTo(desk.x - 10, desk.y - 46 + i * 3)
                            .lineTo(
                                desk.x - 5 + Math.sin(phase + i) * 3,
                                desk.y - 49 + i * 3,
                            )
                            .stroke({
                                color: 0xb5e6e0,
                                width: 0.7,
                                alpha: 0.65,
                            });
                }
            }
        }
        // The studio cat is decoration, never a role or a work indicator. A slow corridor patrol.
        const cycle = elapsed / 1000;
        const walk = !still && cycle % 44 < 26;
        const progress = walk ? (cycle % 44) / 26 : 1;
        const travel =
            Math.floor(cycle / 44) % 2 === 0 ? progress : 1 - progress;
        const p = iso(4.6 + travel * 3.1, 4.1 + travel * 2.2);
        const loved = !still && now < this.catLovedUntil;
        const bob = loved
            ? Math.abs(Math.sin(cycle * 5)) * 4
            : walk
              ? Math.abs(Math.sin(cycle * 7)) * 0.8
              : 0;
        const x = p.x,
            y = p.y - bob;
        g.ellipse(x, y + 1, 10, 3).fill({ color: 0x070d17, alpha: 0.35 });
        g.ellipse(x, y - 5, 8, 4.2).fill(0xc8bfae);
        g.circle(x + 6, y - 9, 4).fill(0xdfd3bc);
        g.poly([x + 3, y - 11, x + 3, y - 16, x + 6, y - 12]).fill(0xdfd3bc);
        g.poly([x + 7, y - 12, x + 11, y - 15, x + 10, y - 9]).fill(0xdfd3bc);
        g.circle(x + 8, y - 9, 0.65).fill(0x263544);
        g.moveTo(x - 7, y - 6)
            .quadraticCurveTo(
                x - 16,
                y - 15 + Math.sin(cycle * 2) * 2,
                x - 11,
                y - 17,
            )
            .stroke({ color: 0xc8bfae, width: 2.2 });
        for (const dx of [-4, 3])
            g.moveTo(x + dx, y - 2)
                .lineTo(
                    x + dx + (walk ? Math.sin(cycle * 7 + dx) * 2 : 0),
                    y + 1,
                )
                .stroke({ color: 0xc8bfae, width: 2 });
        if (loved) {
            const lift = (cycle * 12) % 17;
            const hx = x + 3,
                hy = y - 23 - lift;
            g.moveTo(hx, hy + 3)
                .bezierCurveTo(hx - 10, hy - 3, hx - 3, hy - 8, hx, hy - 3)
                .bezierCurveTo(hx + 4, hy - 9, hx + 11, hy - 3, hx, hy + 3)
                .fill({ color: 0xe8a5af, alpha: 1 - lift / 22 });
        }
        // A small kinetic sculpture at the lounge; an ornament, never an activity indicator.
        const ornament = iso(4.4, 4.3);
        g.ellipse(ornament.x, ornament.y, 11, 5).fill({
            color: 0x78959f,
            alpha: 0.3,
        });
        g.ellipse(
            ornament.x,
            ornament.y - 19,
            13,
            3 + Math.abs(Math.sin(cycle * 0.5)) * 5,
        ).stroke({ color: 0xc1b6df, alpha: 0.6, width: 0.8 });
        g.circle(ornament.x, ornament.y - 19, 3).fill({
            color: 0xe0c6a1,
            alpha: 0.8,
        });
        // Soft dust motes in the window light, deliberately neutral and away from status rings.
        for (let i = 0; i < 9; i++) {
            const a = cycle * 0.025 + i * 0.71;
            g.circle(
                200 + i * 68 + Math.sin(a) * 9,
                94 + (i % 3) * 38 + Math.cos(a) * 6,
                0.7,
            ).fill({ color: 0xf4dfbd, alpha: 0.15 + (Math.sin(a) + 1) * 0.08 });
        }
    }

    private startTicker(): void {
        this.app.ticker.maxFPS = this.playing ? 60 : 24;
        if (this.ticking) return;
        this.ticking = true;
        this.app.ticker.add(this.tick);
        this.app.ticker.start();
    }

    private stopTicker(): void {
        if (!this.ticking) return;
        this.ticking = false;
        this.app.ticker.remove(this.tick);
        this.app.ticker.stop();
        this.render();
    }

    /** True while a real transition or explicitly enabled visible atmosphere is rendering. */
    get isTicking(): boolean {
        return this.ticking;
    }

    /** Draw calls the last frame would need are bounded by the atlas pages; exposed for the perf evidence. */
    get textureSourceCount(): number {
        return this.sources.length + (this.floorTexture ? 1 : 0);
    }

    private render(): void {
        if (!this.destroyed && !this.ticking) this.app.render();
    }

    destroy(): void {
        if (this.destroyed) return;
        this.destroyed = true;
        document.removeEventListener(
            "visibilitychange",
            this.visibilityChanged,
        );
        this.app.ticker.remove(this.tick);
        this.app.destroy({ removeView: true }, { children: true });
        for (const p of this.tex.values()) p.texture.destroy(false);
        for (const s of this.sources) s.destroy();
        this.floorTexture?.destroy(true);
        this.tex.clear();
        this.figures.clear();
    }
}

function dashed(
    g: Graphics,
    a: { x: number; y: number },
    b: { x: number; y: number },
    width: number,
) {
    const dx = b.x - a.x;
    const dy = b.y - a.y;
    const len = Math.hypot(dx, dy);
    if (len < 1) return;
    const dash = 6;
    const gap = 5;
    for (let d = 0; d < len; d += dash + gap) {
        const e = Math.min(len, d + dash);
        g.moveTo(a.x + (dx * d) / len, a.y + (dy * d) / len).lineTo(
            a.x + (dx * e) / len,
            a.y + (dy * e) / len,
        );
    }
    g.stroke({ width, color: 0xc9d2d8, alpha: 0.7 });
}

function litKey(station: StationId, index: number): string {
    return `${station}:${index}`;
}
