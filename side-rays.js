(() => {
  const PIXEL_BUDGET = 2.4e6;
  const TAU = Math.PI * 2;
  const ORIGINS = {
    'top-right': { flipX: 0, flipY: 0, side: 0 },
    'top-left': { flipX: 1, flipY: 0, side: 0 },
    'bottom-right': { flipX: 0, flipY: 1, side: 0 },
    'bottom-left': { flipX: 1, flipY: 1, side: 0 },
    right: { flipX: 0, flipY: 0, side: 1 },
    left: { flipX: 1, flipY: 0, side: 1 },
  };

  const VERTEX = `#version 300 es
const vec2 corners[3] = vec2[3](vec2(-1.0, -1.0), vec2(3.0, -1.0), vec2(-1.0, 3.0));
void main() {
  gl_Position = vec4(corners[gl_VertexID], 0.0, 1.0);
}`;

  const FRAGMENT = `#version 300 es
precision highp float;
uniform vec2 uResolution;
uniform float uTime;
uniform vec3 uColorA;
uniform vec3 uColorB;
uniform float uBlend;
uniform float uIntensity;
uniform float uSpread;
uniform float uDensity;
uniform float uSharpness;
uniform float uFalloff;
uniform float uGlow;
uniform float uSaturation;
uniform float uDust;
uniform float uOpacity;
uniform float uReveal;
uniform float uLight;
uniform vec3 uFrame;
uniform float uAim;
uniform vec3 uFocus;
uniform float uSway;
out vec4 fragColor;

float hash(vec2 p) {
  p = fract(p * vec2(123.34, 456.21));
  p += dot(p, p + 45.32);
  return fract(p.x * p.y);
}

float noise(vec2 p) {
  vec2 i = floor(p);
  vec2 f = p - i;
  vec2 w = f * f * f * (f * (f * 6.0 - 15.0) + 10.0);
  float a = hash(i);
  float b = hash(i + vec2(1.0, 0.0));
  float c = hash(i + vec2(0.0, 1.0));
  float d = hash(i + vec2(1.0, 1.0));
  return mix(mix(a, b, w.x), mix(c, d, w.x), w.y);
}

float shafts(float u, float t, float seed, float aa) {
  float sway = (0.4 * sin(t * 0.31 + seed) + 0.24 * sin(t * 0.17 + seed * 2.3)) * uSway;
  float n = 0.7 * noise(vec2(u + sway + seed, t * 0.3)) + 0.3 * noise(vec2(u * 2.4 + sway * 1.5 + seed * 1.7, t * 0.45 + 3.0));
  float width = mix(0.5, 0.1, uSharpness);
  float s = mix(smoothstep(0.5 - width, 0.5 + width, n), 0.5, aa);
  return mix(0.05, 1.0, s);
}

float motes(vec2 p, float cell, float t, float seed) {
  p += vec2(t * 0.021, -t * 0.013) + seed * 7.31;
  vec2 grid = p / cell;
  vec2 id = floor(grid);
  vec2 f = grid - id;
  float h = hash(id + seed);
  if (h > 0.5) return 0.0;
  vec2 center = 0.25 + 0.5 * vec2(hash(id + 1.7 + seed), hash(id + 3.1 + seed));
  center += 0.1 * vec2(sin(t * 0.7 + h * 31.0), cos(t * 0.6 + h * 23.0));
  float size = mix(0.035, 0.09, hash(id + 5.3 + seed));
  float edge = length(fwidth(grid)) * 0.7;
  float twinkle = 0.55 + 0.45 * sin(t * 1.9 + h * 41.0);
  return (1.0 - smoothstep(size - edge, size + edge, length(f - center))) * twinkle;
}

void main() {
  float aspect = uResolution.x / uResolution.y;
  vec2 q = (gl_FragCoord.xy - 0.5 * uResolution) / uResolution.y;
  if (uFrame.x > 0.5) q.x = -q.x;
  if (uFrame.y > 0.5) q.y = -q.y;
  vec2 source = uFrame.z > 0.5 ? vec2(aspect * 0.5 + 0.42, 0.3) : vec2(aspect * 0.5 + 0.1, 0.62);
  float heading = (uFrame.z > 0.5 ? 3.42 : -2.48) + uAim + 0.035 * sin(uTime * 0.21) * uSway;
  vec2 v = q - source;
  float r = length(v);
  float angle = mod(atan(v.y, v.x) - heading + 3.14159265, 6.28318531) - 3.14159265;
  float t = uTime;
  float u = angle * uDensity;
  float aa = smoothstep(0.12, 0.45, fwidth(u));
  float offset = uSpread * 0.22;
  float fanA = exp(-pow((angle + offset) / uSpread, 2.0) * 1.4);
  float fanB = exp(-pow((angle - offset) / (uSpread * 1.15), 2.0) * 1.4);
  float focus = 1.0 + uFocus.z * exp(-pow((angle - uFocus.x) / uFocus.y, 2.0));
  float lightA = fanA * shafts(u, t, 0.0, aa) * focus;
  float lightB = fanB * shafts(u * 0.83, t * 0.6, 17.0, aa) * focus;
  float reach = 1.0 / (1.0 + pow(r / 0.4, uFalloff));
  vec3 glowColor = mix(uColorA, uColorB, uBlend);
  vec3 light = (uColorA * lightA * (1.0 - uBlend) + uColorB * lightB * uBlend) * 2.0 * reach;
  light += glowColor * uGlow * exp(-pow(r / 0.4, 2.0));
  if (uDust > 0.0) {
    float sparkle = motes(q, 0.06, t, 0.0) + 0.7 * motes(q, 0.038, t * 0.8, 9.0);
    light += mix(glowColor, vec3(1.0), 0.6) * sparkle * (lightA + lightB) * reach * uDust * 2.5;
  }
  light *= uIntensity * (1.0 - smoothstep(uReveal * 2.6 - 0.45, uReveal * 2.6, r)) * smoothstep(0.0, 0.35, uReveal);
  float gray = dot(light, vec3(0.2126, 0.7152, 0.0722));
  light = max(mix(vec3(gray), light, uSaturation), 0.0);
  float peak = max(light.r, max(light.g, light.b));
  float grain = (fract(52.9829189 * fract(dot(gl_FragCoord.xy, vec2(0.06711056, 0.00583715)))) - 0.5) / 255.0;
  float mapped = 1.0 - exp(-peak);
  vec3 tone = light * (mapped / max(peak, 1e-4));
  tone = mix(tone, vec3(mapped), smoothstep(0.7, 1.0, mapped) * 0.55);
  vec3 shown = clamp(tone * uOpacity, 0.0, 1.0);
  float alpha = max(shown.r, max(shown.g, shown.b));
  vec3 color = clamp(shown * alpha + grain, 0.0, 1.0);
  fragColor = vec4(min(color, vec3(alpha)), alpha);
}`;

  function parseColor(val) {
    const cleaned = String(val || '').replace('#', '').trim();
    const num = parseInt(cleaned, 16);
    if (isNaN(num)) return [1, 1, 1];
    return [((num >> 16) & 255) / 255, ((num >> 8) & 255) / 255, (num & 255) / 255];
  }
  function clamp(val, min, max) {
    return Math.min(Math.max(val, min), max);
  }

  function mount() {
    if (document.querySelector('.side-rays-host')) return;
    const wrapper = document.createElement('div');
    wrapper.className = 'fixed inset-0 z-0 pointer-events-none overflow-hidden';
    wrapper.setAttribute('aria-hidden', 'true');

    const host = document.createElement('div');
    host.className = 'side-rays-host';
    host.style.cssText = 'position:absolute;inset:0;width:100%;height:100%;overflow:hidden;pointer-events:none;';

    const canvas = document.createElement('canvas');
    canvas.className = 'side-rays__canvas';
    canvas.style.cssText = 'position:absolute;inset:0;display:block;width:100%;height:100%;';

    host.appendChild(canvas);
    wrapper.appendChild(host);
    document.body.prepend(wrapper);

    const gl = canvas.getContext('webgl2', {
      alpha: true,
      premultipliedAlpha: true,
      antialias: false,
      depth: false,
      stencil: false,
      powerPreference: 'high-performance',
    });
    if (!gl) return;

    const compile = (type, src) => {
      const s = gl.createShader(type);
      gl.shaderSource(s, src);
      gl.compileShader(s);
      if (!gl.getShaderParameter(s, gl.COMPILE_STATUS)) return null;
      return s;
    };
    const vs = compile(gl.VERTEX_SHADER, VERTEX);
    const fs = compile(gl.FRAGMENT_SHADER, FRAGMENT);
    if (!vs || !fs) return;
    const prog = gl.createProgram();
    gl.attachShader(prog, vs);
    gl.attachShader(prog, fs);
    gl.linkProgram(prog);
    if (!gl.getProgramParameter(prog, gl.LINK_STATUS)) return;

    const uniforms = {};
    [
      'uResolution', 'uTime', 'uColorA', 'uColorB', 'uBlend', 'uIntensity', 'uSpread',
      'uDensity', 'uSharpness', 'uFalloff', 'uGlow', 'uSaturation', 'uDust', 'uOpacity',
      'uReveal', 'uLight', 'uFrame', 'uAim', 'uFocus', 'uSway',
    ].forEach((n) => { uniforms[n] = gl.getUniformLocation(prog, n); });

    const vao = gl.createVertexArray();
    const settings = {
      colorA: parseColor('#FFC46B'),
      colorB: parseColor('#9E1B1E'),
      blend: 0.85,
      frame: ORIGINS['top-right'],
      speed: 4.3 * 0.4,
      intensity: 1.75 * 0.75,
      spread: 2.4 * 0.225,
      density: 4.5,
      sharpness: 0.42,
      tilt: 0,
      falloff: 1.7,
      glow: 0.95 * 1.2,
      saturation: 1,
      dust: 0.35,
      opacity: 0.82,
    };

    const reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const pointer = { x: 0, y: 0, inside: false };
    const aim = { value: 0, velocity: 0 };
    const focus = { angle: 0, strength: 0 };
    let time = Math.random() * 100;
    let reveal = reduced ? 1 : 0;
    let raf = 0;
    let last = 0;

    const resize = () => {
      const rect = host.getBoundingClientRect();
      const w = Math.max(1, rect.width);
      const h = Math.max(1, rect.height);
      const ratio = Math.min(window.devicePixelRatio || 1, 2, Math.sqrt(PIXEL_BUDGET / (w * h)));
      canvas.width = Math.max(1, Math.round(w * ratio));
      canvas.height = Math.max(1, Math.round(h * ratio));
    };

    const frame = (now) => {
      const dt = last ? Math.min(0.1, (now - last) / 1000) : 0.016;
      last = now;
      if (!reduced) time += dt * settings.speed;
      reveal = Math.min(1, reveal + dt * 1.6);

      const aspect = canvas.width / canvas.height;
      let target = 0;
      let focusAngle = 0;
      let focusTarget = 0;
      if (pointer.inside) {
        const nx = (pointer.x / host.clientWidth) * 2 - 1;
        const ny = (pointer.y / host.clientHeight) * 2 - 1;
        const qx = nx * aspect * 0.5;
        const qy = -ny * 0.5;
        const sx = aspect * 0.5 + 0.1;
        const sy = 0.62;
        const base = -2.48;
        const targetAngle = Math.atan2(qy - sy, qx - sx);
        let diff = ((targetAngle - base + Math.PI) % TAU) - Math.PI;
        if (diff < -Math.PI) diff += TAU;
        target = clamp(diff * 0.5, -0.6, 0.6);
        focusAngle = diff;
        focusTarget = 1;
      }

      const ease = 1 - Math.exp(-dt * 9);
      focus.angle += (focusAngle - focus.angle) * ease;
      focus.strength += (focusTarget - focus.strength) * ease;
      const stiffness = 18;
      const damping = 2 * Math.sqrt(stiffness);
      aim.velocity += ((target - aim.value) * stiffness - aim.velocity * damping) * dt;
      aim.value += aim.velocity * dt;

      gl.viewport(0, 0, canvas.width, canvas.height);
      gl.useProgram(prog);
      gl.bindVertexArray(vao);
      gl.uniform2f(uniforms.uResolution, canvas.width, canvas.height);
      gl.uniform1f(uniforms.uTime, time);
      gl.uniform3f(uniforms.uColorA, settings.colorA[0], settings.colorA[1], settings.colorA[2]);
      gl.uniform3f(uniforms.uColorB, settings.colorB[0], settings.colorB[1], settings.colorB[2]);
      gl.uniform1f(uniforms.uBlend, settings.blend);
      gl.uniform1f(uniforms.uIntensity, settings.intensity);
      gl.uniform1f(uniforms.uSpread, settings.spread);
      gl.uniform1f(uniforms.uDensity, settings.density);
      gl.uniform1f(uniforms.uSharpness, settings.sharpness);
      gl.uniform1f(uniforms.uFalloff, settings.falloff);
      gl.uniform1f(uniforms.uGlow, settings.glow);
      gl.uniform1f(uniforms.uSaturation, settings.saturation);
      gl.uniform1f(uniforms.uDust, settings.dust);
      gl.uniform1f(uniforms.uOpacity, settings.opacity);
      gl.uniform1f(uniforms.uReveal, 1 - Math.pow(1 - reveal, 3));
      gl.uniform1f(uniforms.uLight, 0);
      gl.uniform3f(uniforms.uFrame, settings.frame.flipX, settings.frame.flipY, settings.frame.side);
      gl.uniform1f(uniforms.uAim, settings.tilt + aim.value);
      gl.uniform3f(uniforms.uFocus, focus.angle, Math.max(0.06, settings.spread * 0.25), focus.strength * 1.4);
      gl.uniform1f(uniforms.uSway, reduced ? 0 : 1);
      gl.drawArrays(gl.TRIANGLES, 0, 3);

      if (!reduced || reveal < 1) {
        raf = requestAnimationFrame(frame);
      }
    };

    window.addEventListener('pointermove', (e) => {
      const r = host.getBoundingClientRect();
      pointer.x = e.clientX - r.left;
      pointer.y = e.clientY - r.top;
      pointer.inside = true;
    }, { passive: true });
    document.documentElement.addEventListener('pointerleave', () => { pointer.inside = false; });
    window.addEventListener('resize', resize, { passive: true });

    resize();
    last = performance.now();
    raf = requestAnimationFrame(frame);
  }

  function setupMobileNav() {
    const header = document.querySelector('header.sticky');
    if (!header || header.querySelector('.mobile-nav-toggle')) return;
    const bar = header.firstElementChild;
    const nav = header.querySelector('nav');
    const phone = header.querySelector('a[href^="tel:"]');
    const actions = bar?.lastElementChild;
    if (!bar || !nav || !actions) return;

    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'mobile-nav-toggle';
    btn.setAttribute('aria-expanded', 'false');
    btn.setAttribute('aria-label', 'Открыть меню');
    btn.innerHTML = '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" d="M4 6h16M4 12h16M4 18h16"/></svg>';
    actions.appendChild(btn);

    const drawer = document.createElement('div');
    drawer.hidden = true;
    drawer.style.cssText = 'border-top:1px solid rgba(255,255,255,0.12);background:rgba(12,13,18,0.96);padding:1rem;display:flex;flex-direction:column;gap:0.75rem;';
    nav.querySelectorAll('a').forEach((a) => {
      const link = document.createElement('a');
      link.href = a.getAttribute('href') || '#';
      link.textContent = a.textContent;
      link.style.cssText = 'color:#ECEAEF;font-size:0.95rem;font-weight:500;padding:0.4rem 0;text-decoration:none;';
      link.addEventListener('click', () => { drawer.hidden = true; btn.setAttribute('aria-expanded', 'false'); });
      drawer.appendChild(link);
    });
    if (phone) {
      const pLink = document.createElement('a');
      pLink.href = phone.getAttribute('href') || '#';
      pLink.textContent = phone.textContent;
      pLink.style.cssText = 'color:#F9BC56;font-size:0.95rem;font-weight:600;padding-top:0.5rem;border-top:1px solid rgba(255,255,255,0.1);text-decoration:none;';
      drawer.appendChild(pLink);
    }
    header.appendChild(drawer);

    btn.addEventListener('click', () => {
      const next = drawer.hidden;
      drawer.hidden = !next;
      btn.setAttribute('aria-expanded', next ? 'true' : 'false');
    });
  }

  function initAll() {
    mount();
    setupMobileNav();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initAll);
  } else {
    initAll();
  }
})();
