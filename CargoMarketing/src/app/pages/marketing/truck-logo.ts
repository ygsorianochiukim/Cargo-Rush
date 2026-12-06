export async function addTruckLogo(photo: HTMLImageElement, artwork: Blob, x: number, y: number): Promise<File> {
  const scale = Math.min(1, 2160 / Math.max(photo.naturalWidth, photo.naturalHeight));
  const canvas = document.createElement('canvas');
  canvas.width = Math.round(photo.naturalWidth * scale);
  canvas.height = Math.round(photo.naturalHeight * scale);

  const context = canvas.getContext('2d');
  if (!context) throw new Error('Canvas is unavailable.');
  context.fillStyle = '#fff';
  context.fillRect(0, 0, canvas.width, canvas.height);
  context.drawImage(photo, 0, 0, canvas.width, canvas.height);

  const logo = await createImageBitmap(artwork);
  const width = Math.min(canvas.width * 0.28, canvas.height * 0.65 * logo.width / logo.height);
  const height = width * logo.height / logo.width;
  const left = Math.max(0, Math.min(canvas.width - width, x * canvas.width - width / 2));
  const top = Math.max(0, Math.min(canvas.height - height, y * canvas.height - height / 2));
  context.globalCompositeOperation = 'multiply';
  context.globalAlpha = 0.62;
  context.drawImage(logo, left, top, width, height);
  context.globalCompositeOperation = 'source-over';
  context.globalAlpha = 0.48;
  context.drawImage(logo, left, top, width, height);
  logo.close();

  const bytes = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, 'image/jpeg', .92));
  if (!bytes) throw new Error('The branded image could not be created.');
  return new File([bytes], 'cargorush-truck-post.jpg', { type: 'image/jpeg' });
}
