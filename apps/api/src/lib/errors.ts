export class AppError extends Error {
  constructor(
    public statusCode: number,
    public code: string,
    message: string,
    public details?: unknown,
  ) {
    super(message);
  }
}

export const badRequest = (msg: string, details?: unknown) => new AppError(400, 'bad_request', msg, details);
export const notFound = (what = 'Resource') => new AppError(404, 'not_found', `${what} not found`);
export const conflict = (msg: string, details?: unknown) => new AppError(409, 'conflict', msg, details);
export const forbidden = (msg = 'Insufficient permissions') => new AppError(403, 'forbidden', msg);
export const unauthorized = (msg = 'Authentication required') => new AppError(401, 'unauthorized', msg);

/** Error raised by provider adapters. `permanent` errors are not retried by the queue. */
export class ProviderError extends Error {
  constructor(
    message: string,
    public permanent = false,
    public httpStatus?: number,
  ) {
    super(message);
  }
}

/** The operation is not supported or not enabled for this provider. Never retried. */
export class NotSupportedError extends ProviderError {
  constructor(message: string) {
    super(message, true);
  }
}
