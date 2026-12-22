ARG STAGING_API_IMAGE
FROM ${STAGING_API_IMAGE}

COPY --chown=everprop:everprop \
    everprop-api/tests/e2e/gemini-widget-case-worker.php \
    everprop-api/tests/e2e/gemini-widget-database-faults.php \
    everprop-api/tests/e2e/gemini-widget-probe.php \
    everprop-api/tests/e2e/gemini-widget-provider-failures.php \
    everprop-api/tests/e2e/gemini-widget-provider-fixtures.php \
    everprop-api/tests/e2e/gemini-widget-staging-fixtures.php \
    ./tests/e2e/
COPY --chown=everprop:everprop everprop-api/tests/Feature/Evals/EvalCaseSupport.php ./tests/Feature/Evals/

ENTRYPOINT []
CMD ["sleep", "infinity"]
