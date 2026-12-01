import { acquireSharedInstanceLock } from './shared-instance-lock.mjs'

/** Serialize mutating SurveyCheck browser runs against the shared dev instance. */
export default async function globalSetup() {
	await acquireSharedInstanceLock('surveycheck')
}
