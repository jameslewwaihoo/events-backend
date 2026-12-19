FROM node:24-alpine
WORKDIR /app/preview
COPY package.json package-lock.json ./
RUN npm ci --omit=dev --ignore-scripts --no-audit --no-fund
COPY garden-live.mjs ./
ENV NODE_ENV=production
USER node
CMD ["node", "garden-live.mjs"]
