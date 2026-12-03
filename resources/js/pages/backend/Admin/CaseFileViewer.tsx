import { Head, Link } from '@inertiajs/react';

import AdminLayout from '@/layouts/admin-layout';
import { index as casesIndex } from '@/routes/admin/cases';

type ViewerFile = {
    id: number;
    label: string;
    name: string;
    mime: string;
    size: string;
    previewable: boolean;
    kind: 'image' | 'pdf' | 'other';
    rawUrl: string;
    downloadUrl: string;
};

type Props = {
    caseNumber: string;
    file: ViewerFile;
};

export default function CaseFileViewer({ caseNumber, file }: Props) {
    return (
        <AdminLayout>
            <Head title={`${caseNumber} · ${file.name}`} />

            <div className="p-6">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <Link
                            href={casesIndex.url({
                                query: { search: caseNumber },
                            })}
                            className="text-[13px] font-medium text-[#0f766e] hover:underline"
                        >
                            &larr; Back to cases
                        </Link>
                        <h1 className="mt-2 text-[22.5px] leading-[30px] font-bold text-[#050315]">
                            {file.label}
                        </h1>
                        <p className="mt-[1.875px] text-[13.125px] leading-[18.75px] text-[#475569]">
                            Case {caseNumber} · {file.name} · {file.size}
                        </p>
                    </div>

                    <a
                        href={file.downloadUrl}
                        className="inline-flex items-center rounded-md bg-[#0f766e] px-4 py-2 text-[13px] font-semibold text-white hover:bg-[#0d645e]"
                    >
                        Download
                    </a>
                </div>

                <div className="mt-6 overflow-hidden rounded-lg border border-[#e5e7eb] bg-[#f8fafc]">
                    {file.kind === 'image' && (
                        <div className="flex justify-center p-4">
                            <img
                                src={file.rawUrl}
                                alt={file.name}
                                className="max-h-[75vh] max-w-full object-contain"
                            />
                        </div>
                    )}

                    {file.kind === 'pdf' && (
                        <iframe
                            src={file.rawUrl}
                            title={file.name}
                            className="h-[75vh] w-full bg-white"
                        />
                    )}

                    {file.kind === 'other' && (
                        <div className="flex flex-col items-center gap-3 px-6 py-16 text-center">
                            <p className="text-[15px] font-semibold text-[#050315]">
                                This file can&apos;t be previewed in the
                                browser.
                            </p>
                            <p className="text-[13px] text-[#475569]">
                                Please download it to open {file.name} on your
                                computer.
                            </p>
                            <a
                                href={file.downloadUrl}
                                className="mt-2 inline-flex items-center rounded-md bg-[#0f766e] px-5 py-2.5 text-[13px] font-semibold text-white hover:bg-[#0d645e]"
                            >
                                Download file
                            </a>
                        </div>
                    )}
                </div>
            </div>
        </AdminLayout>
    );
}
