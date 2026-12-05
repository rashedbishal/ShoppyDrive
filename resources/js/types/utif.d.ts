/** The small part of the `utif` TIFF decoder that admin-image-format.ts uses (the package ships no types). */
declare module 'utif' {
    interface UtifImage {
        width: number;
        height: number;
    }

    const UTIF: {
        decode(buffer: ArrayBuffer): UtifImage[];
        decodeImage(buffer: ArrayBuffer, image: UtifImage): void;
        toRGBA8(image: UtifImage): Uint8Array;
    };

    export default UTIF;
}
