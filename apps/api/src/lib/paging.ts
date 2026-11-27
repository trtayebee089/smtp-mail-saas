import { z } from 'zod';

export const pageQuery = z.object({
  page: z.coerce.number().int().min(1).default(1),
  pageSize: z.coerce.number().int().min(1).max(200).default(50),
  sort: z.string().optional(),
  dir: z.enum(['asc', 'desc']).default('desc'),
});

export function orderBy(sort: string | undefined, dir: 'asc' | 'desc', allowed: Record<string, string>, fallback: string) {
  const col = (sort && allowed[sort]) || fallback;
  return `ORDER BY ${col} ${dir === 'asc' ? 'ASC' : 'DESC'} NULLS LAST`;
}

/** Tiny parameterised WHERE builder. Column expressions are always constants written in code. */
export class Where {
  parts: string[] = [];
  params: unknown[] = [];
  add(sqlWithQ: string, ...values: unknown[]) {
    let s = sqlWithQ;
    for (const v of values) {
      this.params.push(v);
      s = s.replace('?', `$${this.params.length}`);
    }
    this.parts.push(s);
    return this;
  }
  get sql() {
    return this.parts.length ? `WHERE ${this.parts.join(' AND ')}` : '';
  }
  next() {
    return `$${this.params.length + 1}`;
  }
}
