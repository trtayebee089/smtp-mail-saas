import { gsap } from 'gsap';

export const reducedMotion = () => typeof window !== 'undefined' && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
gsap.defaults({ ease: 'power3.out', duration: 0.5 });

export { gsap };
