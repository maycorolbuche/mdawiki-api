import { caseFold } from "unicode-case-folding";

export function pageAddress(value: string) {
  const slug = value.normalize("NFC").replace(/[^\p{L}\p{M}\p{N}]+/gu, "-").replace(/^-|-$/g, "");
  const identifier = caseFold(slug).normalize("NFD").replace(/\p{M}+/gu, "").normalize("NFC");
  return { slug, identifier };
}

