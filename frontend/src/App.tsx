import { AgentManagement } from "./pages/AgentManagement";
import { ExecutionHistory } from "./pages/ExecutionHistory";
import { IntegrationsPage } from "./pages/IntegrationsPage";
import { ClientsPage } from "./pages/ClientsPage";
import { KnowledgePage } from "./pages/KnowledgePage";
import { StrategyPage } from "./pages/StrategyPage";
import { OccasionsPage } from "./pages/OccasionsPage";
import { OpportunitiesPage } from "./pages/OpportunitiesPage";
import { LessonsPage } from "./pages/LessonsPage";
import { EvalsPage } from "./pages/EvalsPage";
import { TemplateRegistry } from "./pages/TemplateRegistry";
import { Component, type ReactNode } from "react";
import {
    createBrowserRouter,
    Navigate,
    Outlet,
    RouterProvider,
    useLocation,
} from "react-router";
import { AuthProvider, useAuth } from "./auth/auth";
import { I18nProvider, useI18n } from "./i18n/i18n";
import { PAGES } from "./modules";
import { AppShell } from "./pages/AppShell";
import { CommandCenter } from "./pages/CommandCenter";
import { CostsPage } from "./pages/CostsPage";
import { CreativePage } from "./pages/CreativePage";
import { LoginPage } from "./pages/LoginPage";
import { ArchivePage } from "./pages/ArchivePage";
import { CalendarPage } from "./pages/CalendarPage";
import { AdsPage } from "./pages/AdsPage";
import { AnalyticsPage } from "./pages/AnalyticsPage";
import { ModulePage } from "./pages/ModulePage";
import { PublishingPage } from "./pages/PublishingPage";
import { ReportsPage } from "./pages/ReportsPage";
import { ClientReview } from "./pages/ClientReview";
import { EditorPage, VideographerPage } from "./pages/ProductionDashboard";
import { ApprovalsPage } from "./pages/ApprovalsPage";
import { ProducerPage } from "./pages/ProducerPage";
import { QaPage } from "./pages/QaPage";
import { ResearchPage } from "./pages/ResearchPage";
import { SecurityPage } from "./pages/SecurityPage";
import { EmptyState, Logo } from "./ui/primitives";

/** Session guard: unknown session waits, no session goes to login, an unreachable API says so. */
function RequireAuth() {
    const { status, recheck } = useAuth();
    const { t } = useI18n();
    const location = useLocation();

    if (status === "checking") {
        return (
            <div
                className="grid h-dvh place-items-center bg-canvas"
                role="status"
                aria-label={t("common.loading")}
            >
                <Logo withName={false} />
            </div>
        );
    }
    if (status === "unreachable") {
        return (
            <main className="grid h-dvh place-items-center bg-canvas px-8">
                <div className="flex max-w-md flex-col gap-4">
                    <EmptyState
                        icon="system"
                        title={t("login.error.network")}
                        tone="danger"
                    />
                    <button
                        type="button"
                        onClick={recheck}
                        className="w-fit rounded-chip border border-line-strong px-3 py-1.5 text-13 text-ink-1 hover:bg-raised"
                    >
                        {t("common.retry")}
                    </button>
                </div>
            </main>
        );
    }
    if (status === "signed-out")
        return (
            <Navigate
                to="/login"
                replace
                state={{ from: location.pathname + location.search }}
            />
        );
    return <Outlet />;
}

function NotFound() {
    const { t } = useI18n();
    return (
        <main id="main" className="flex-1 px-8 py-10">
            <EmptyState icon="dot" title={t("notFound.title")}>
                {t("notFound.body")}
            </EmptyState>
        </main>
    );
}

class ErrorBoundary extends Component<
    { children: ReactNode; message: string },
    { error: Error | null }
> {
    override state: { error: Error | null } = { error: null };
    static getDerivedStateFromError(error: Error) {
        return { error };
    }
    override render() {
        if (this.state.error) {
            return (
                <main className="px-8 py-10">
                    <EmptyState
                        icon="system"
                        title={this.props.message}
                        tone="danger"
                    >
                        <p className="bidi-plain">{this.state.error.message}</p>
                    </EmptyState>
                </main>
            );
        }
        return this.props.children;
    }
}

function Boundary({ children }: { children: ReactNode }) {
    const { t } = useI18n();
    return (
        <ErrorBoundary message={t("error.boundary")}>{children}</ErrorBoundary>
    );
}

const router = createBrowserRouter([
    { path: "/login", element: <LoginPage /> },
    {
        element: <RequireAuth />,
        children: [
            {
                element: <AppShell />,
                children: [
                    {
                        index: true,
                        element: (
                            <Boundary>
                                <CommandCenter />
                            </Boundary>
                        ),
                    },
                    {
                        path: "/costs",
                        element: (
                            <Boundary>
                                <CostsPage />
                            </Boundary>
                        ),
                    },
                    { path: "/creative", element: <Boundary><CreativePage /></Boundary> },
                    { path: "/history", element: <Boundary><ExecutionHistory /></Boundary> },
                    { path: "/runs", element: <Boundary><ExecutionHistory /></Boundary> },
                    { path: "/agents", element: <Boundary><AgentManagement /></Boundary> },
                    { path: "/integrations", element: <Boundary><IntegrationsPage /></Boundary> },
                    { path: "/clients", element: <Boundary><ClientsPage /></Boundary> },
                    { path: "/knowledge", element: <Boundary><KnowledgePage /></Boundary> },
                    { path: "/occasions", element: <Boundary><OccasionsPage /></Boundary> },
                    { path: "/opportunities", element: <Boundary><OpportunitiesPage /></Boundary> },
                    { path: "/lessons", element: <Boundary><LessonsPage /></Boundary> },
                    { path: "/evals", element: <Boundary><EvalsPage /></Boundary> },
                    { path: "/strategy", element: <Boundary><StrategyPage /></Boundary> },
                    { path: "/archive", element: <Boundary><ArchivePage /></Boundary> },
                    { path: "/calendar", element: <Boundary><CalendarPage /></Boundary> },
                    { path: "/videographer", element: <Boundary><VideographerPage /></Boundary> },
                    { path: "/editor", element: <Boundary><EditorPage /></Boundary> },
                    { path: "/review", element: <Boundary><ClientReview /></Boundary> },
                    { path: "/templates", element: <Boundary><TemplateRegistry /></Boundary> },
                    { path: "/publishing", element: <Boundary><PublishingPage /></Boundary> },
                    { path: "/advertising", element: <Boundary><AdsPage /></Boundary> },
                    { path: "/analytics", element: <Boundary><AnalyticsPage /></Boundary> },
                    { path: "/reports", element: <Boundary><ReportsPage /></Boundary> },
                    { path: "/approvals", element: <Boundary><ApprovalsPage /></Boundary> },
                    { path: "/research", element: <Boundary><ResearchPage /></Boundary> },
                    { path: "/qa", element: <Boundary><QaPage /></Boundary> },
                    { path: "/production", element: <Boundary><ProducerPage /></Boundary> },
                    { path: "/security", element: <Boundary><SecurityPage /></Boundary> },
                    ...PAGES.filter((p) => p.delivery !== "built").map((p) => ({
                        path: p.path,
                        element: <ModulePage page={p} />,
                    })),
                    { path: "*", element: <NotFound /> },
                ],
            },
        ],
    },
]);

export function App() {
    return (
        <I18nProvider>
            <AuthProvider>
                <RouterProvider router={router} />
            </AuthProvider>
        </I18nProvider>
    );
}
