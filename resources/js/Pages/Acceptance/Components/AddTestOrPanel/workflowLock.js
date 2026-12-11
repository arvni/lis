// An item that is already under way can only move to a method on the workflow it
// is running; a started item whose method has no workflow cannot move at all.
export const sameWorkflow = (method, workflowLock) =>
    workflowLock?.workflowId != null && method?.workflow_id === workflowLock.workflowId;
