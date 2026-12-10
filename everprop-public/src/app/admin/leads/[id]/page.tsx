import LeadDetailView from "@/components/admin/LeadDetailView";

type Props = {
  params: Promise<{ id: string }>;
  searchParams: Promise<{ renovar?: string | string[] }>;
};

export default async function LeadDetailPage({ params, searchParams }: Props) {
  const { id } = await params;
  // EVP-232: "Renovar" in Cartera lands here with the follow-up editor open.
  const { renovar } = await searchParams;

  return <LeadDetailView leadId={id} openFollowUp={renovar === "1"} />;
}
