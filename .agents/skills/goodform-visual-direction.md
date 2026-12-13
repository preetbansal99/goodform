---
name: goodform-visual-direction
description: Anti-slop art direction for Goodform social media image generation. Combines reductive editorial minimalism, cult-brand framing, and Swiss canvas geometry to produce crisp ChatGPT image prompts, strict avoidance rules, and brand-locked fallback SVG plates.
triggers:
  - visual
  - image
  - graphic
  - carousel
  - story
  - poster
  - design
---

# Goodform Visual Direction (Anti-Slop)

## Core Doctrine
1. **Lock Brand Tokens First**: Pull tone, palette (1 surface, 1 neutral ink, 1 primary accent), audience, and visual rules from the workspace `BrandProfile`. Never override native brand colors with generic AI aesthetics.
2. **One Named Preset Per Run**: Never prompt with vague terms like "modern, clean, sleek." Commit to one preset: `editorial`, `cult_brand`, `swiss_grid`, or `frosted_story`.
3. **Mies Subtractive Discipline**: Preserve 25–35% unobstructed negative space. Every object, shadow, and surface must earn its place.
4. **Zero Baked-In Text**: ChatGPT image generation renders scene, mood, lighting, and composition only. Never ask the image model to draw headlines, paragraphs, labels, or logos; typography belongs in Goodform's canvas or caption layer.
5. **Distinct Angles, Never Clones**: When generating 2–4 images, vary framing and camera distance (`hero_object`, `environmental_context`, `overhead_orthogonal`, `atmospheric_negative_space`) so every image offers a genuinely different composition.

## Presets
- **`editorial`**: Tactile warm daylight, architectural stillness, natural linen/stone/paper textures, 50mm shallow depth of field, subtle film grain, Mies reductive framing.
- **`cult_brand`**: High-contrast consumer-tech photography, matte anodized/ceramic surfaces, crisp directional studio key light, brutalist-minimal staging, zero floating UI callouts.
- **`swiss_grid`**: Flat architectural color-blocking, strict orthogonal geometry, exhibition poster atmosphere, 35%+ open negative space, sculptural shadows, zero baked-in letters.
- **`frosted_story`**: Calm 9:16 vertical daylight composition, Apple-inspired translucent frosted glass planes, soft ambient diffusion, mandatory unobstructed bottom 15% safe zone for native Story stickers.

## Hard Anti-Slop Blocklist (Always Enforced)
- No glowing neon gradients, cyberpunk purple/cyan halos, or dark-void glow effects.
- No floating 3D smartphones, tilted isometric mockups, or thin white callout arrows.
- No baked-in text, fake typography, watermarks, gibberish UI words, or logos.
- No generic smiling stock people, corporate handshake scenes, or uncanny AI faces.
- No busy cluttered collages, stacked rounded SaaS cards, or sparkle/starburst icons.
