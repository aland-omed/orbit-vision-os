import { Fragment } from "react";
import { Link } from "react-router";
import { useI18n } from "../i18n/i18n";
import { GROUPS, type ModulePage as ModulePageDef } from "../modules";
import { Icon } from "../ui/Icon";

/**
 * A module page that is not built yet: what will appear, why it is empty, and which phase and
 * step of the roadmap delivers it. No sample data, no placeholder charts.
 */
export function ModulePage({ page }: { page: ModulePageDef }) {
    const { t, tRich } = useI18n();
    const group = GROUPS.find((g) => g.id === page.group);
    const delivery = page.delivery === "built" ? null : page.delivery;

    return (
        <main
            id="main"
            className="min-h-0 flex-1 overflow-y-auto"
            data-testid={`module-${page.id}`}
        >
            <div className="mx-auto flex max-w-3xl flex-col gap-8 px-8 py-10">
                <header className="flex flex-col gap-2">
                    {group && (
                        <p className="text-12 font-medium text-ink-3">
                            {t(group.label)}
                        </p>
                    )}
                    <h1 className="text-32 font-semibold tracking-[-0.015em] text-ink-1">
                        {t(page.label)}
                    </h1>
                </header>

                <section
                    className="rounded-card border border-line bg-surface"
                    aria-labelledby="delivery-title"
                >
                    <div className="flex flex-wrap items-center gap-3 border-b border-line px-5 py-3.5">
                        <span className="inline-flex items-center gap-1.5 rounded-chip border border-line bg-raised px-2 py-0.5 text-12 text-ink-2">
                            <span
                                className="size-1.5 rounded-full border border-ink-3"
                                aria-hidden="true"
                            />
                            {t("module.notBuilt")}
                        </span>
                        <h2
                            id="delivery-title"
                            className="text-14 font-medium text-ink-1"
                            data-testid="module-delivery"
                        >
                            {delivery
                                ? tRich(delivery.steps.length > 1 ? "module.arrivesInSteps" : "module.arrivesIn", {
                                      phase: <bdi className="tabular-nums">{delivery.phase}</bdi>,
                                      [delivery.steps.length > 1 ? "steps" : "step"]: delivery.steps.map((step, i) => (
                                          <Fragment key={step}>
                                              {i > 0 && " · "}
                                              <bdi>
                                                  <code dir="ltr" className="mx-0.5 rounded-chip bg-canvas px-1.5 py-0.5 text-13 text-ink-1">
                                                      {step}
                                                  </code>
                                              </bdi>
                                          </Fragment>
                                      )),
                                  })
                                : t("module.notScheduled")}
                        </h2>
                    </div>
                    <div className="grid gap-6 px-5 py-5 sm:grid-cols-[1fr_1fr]">
                        <div>
                            <h3 className="text-12 font-medium text-ink-3">
                                {t("module.whatAppears")}
                            </h3>
                            <p className="mt-2 text-14 text-ink-1">
                                {t(page.about)}
                            </p>
                        </div>
                        <div>
                            <p className="text-13 text-ink-2">
                                {delivery
                                    ? t("module.whyEmpty")
                                    : t("module.notScheduledBody")}
                            </p>
                            {page.id === "settings" && (
                                <p className="mt-2 text-13 text-ink-2">
                                    {t("module.languageHint")}
                                </p>
                            )}
                        </div>
                    </div>
                </section>

                <Link
                    to="/"
                    className="inline-flex w-fit items-center gap-2 rounded-chip px-1 py-1 text-13 text-ink-2 hover:text-ink-1"
                >
                    <Icon name="home" size={16} />
                    {t("module.backHome")}
                </Link>
            </div>
        </main>
    );
}
