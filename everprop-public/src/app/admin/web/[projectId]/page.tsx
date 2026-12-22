import WebProjectEditor from "@/components/admin/web/WebProjectEditor";

type Props = {
  params: Promise<{ projectId: string }>;
  searchParams: Promise<{ vista?: string }>;
};

export default async function WebProjectPage({ params, searchParams }: Props) {
  const [{ projectId }, { vista }] = await Promise.all([params, searchParams]);
  return <WebProjectEditor key={projectId} projectId={projectId} initialPreview={vista === "previa"} />;
}
