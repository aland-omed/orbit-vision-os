import { CanvasSource, Rectangle, Texture } from "pixi.js";
import { ART_RESOLUTION } from "../art";

/**
 * Texture atlas for the office art. Every SVG is rasterized at 2× once, packed into a few canvases
 * (shelf packing, pages of at most `PAGE_MAX` px) and handed out as sub-textures of one GPU
 * source per page, so drawing the whole floor costs a handful of texture binds instead of one
 * per sprite (p5.polish). The floor is the one large piece and keeps its own texture.
 */

export const PAGE_MAX = 4096;
const PAD = 2;

export interface PackItem {
    id: string;
    w: number;
    h: number;
}
export interface Placed extends PackItem {
    x: number;
    y: number;
    page: number;
}

/** Shelf packing, tallest first: items on a row share the row's height; a full page starts the next. */
export function packShelves(
    items: PackItem[],
    maxSize: number = PAGE_MAX,
    pad: number = PAD,
): { placed: Placed[]; pages: { w: number; h: number }[] } {
    const sorted = [...items].sort(
        (a, b) => b.h - a.h || a.id.localeCompare(b.id),
    );
    const placed: Placed[] = [];
    const pages: { w: number; h: number }[] = [];
    let page = 0;
    let x = 0;
    let y = 0;
    let rowH = 0;
    let pageW = 0;
    const closePage = () => {
        pages[page] = { w: pageW, h: y + rowH };
    };
    for (const item of sorted) {
        const w = item.w + pad;
        const h = item.h + pad;
        if (w > maxSize || h > maxSize)
            throw new Error(
                `atlas: ${item.id} does not fit a ${maxSize} px page`,
            );
        if (x + w > maxSize) {
            y += rowH;
            x = 0;
            rowH = 0;
        }
        if (y + h > maxSize) {
            closePage();
            page += 1;
            x = 0;
            y = 0;
            rowH = 0;
            pageW = 0;
        }
        placed.push({ ...item, x, y, page });
        x += w;
        rowH = Math.max(rowH, h);
        pageW = Math.max(pageW, x);
    }
    if (placed.length > 0) closePage();
    return { placed, pages };
}

async function decode(svg: string): Promise<HTMLImageElement> {
    const img = new Image();
    img.decoding = "async";
    img.src = `data:image/svg+xml;charset=utf-8,${encodeURIComponent(svg)}`;
    await img.decode();
    return img;
}

export interface Packed {
    texture: Texture;
    /** Logical size (SVG user units). */
    width: number;
    height: number;
}

/**
 * Rasterizes a batch of SVGs and returns their textures. Batches are independent pages, so the
 * essential set can be drawn at once and the rest packed later without rebuilding anything.
 */
export async function packSvgs(
    svgs: Map<string, string>,
): Promise<{ textures: Map<string, Packed>; sources: CanvasSource[] }> {
    const images = new Map<string, HTMLImageElement>();
    await Promise.all(
        [...svgs].map(async ([id, svg]) => {
            images.set(id, await decode(svg));
        }),
    );
    const items: PackItem[] = [...images].map(([id, img]) => ({
        id,
        w: Math.ceil(img.naturalWidth * ART_RESOLUTION),
        h: Math.ceil(img.naturalHeight * ART_RESOLUTION),
    }));
    const { placed, pages } = packShelves(items);
    const canvases = pages.map((p) => {
        const canvas = document.createElement("canvas");
        canvas.width = Math.max(1, p.w);
        canvas.height = Math.max(1, p.h);
        return canvas;
    });
    for (const p of placed) {
        const img = images.get(p.id);
        const canvas = canvases[p.page];
        const ctx = canvas?.getContext("2d");
        if (!img || !ctx) throw new Error("office art: no 2d context");
        ctx.drawImage(img, p.x, p.y, p.w, p.h);
    }
    const sources = canvases.map(
        (resource) =>
            new CanvasSource({ resource, resolution: ART_RESOLUTION }),
    );
    const textures = new Map<string, Packed>();
    for (const p of placed) {
        const source = sources[p.page];
        if (!source) continue;
        // Frames are in logical units (pixels / resolution).
        const frame = new Rectangle(
            p.x / ART_RESOLUTION,
            p.y / ART_RESOLUTION,
            p.w / ART_RESOLUTION,
            p.h / ART_RESOLUTION,
        );
        textures.set(p.id, {
            texture: new Texture({ source, frame }),
            width: p.w / ART_RESOLUTION,
            height: p.h / ART_RESOLUTION,
        });
    }
    return { textures, sources };
}

/** One texture on its own source (the floor). */
export async function rasterizeSingle(svg: string): Promise<Texture> {
    const img = await decode(svg);
    const canvas = document.createElement("canvas");
    canvas.width = Math.ceil(img.naturalWidth * ART_RESOLUTION);
    canvas.height = Math.ceil(img.naturalHeight * ART_RESOLUTION);
    const ctx = canvas.getContext("2d");
    if (!ctx) throw new Error("office art: no 2d context");
    ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
    return new Texture({
        source: new CanvasSource({
            resource: canvas,
            resolution: ART_RESOLUTION,
        }),
    });
}
