#!/usr/bin/env node
// Runs one Xray Cloud GraphQL request with XRAY_CLIENT_ID / XRAY_CLIENT_SECRET from a .env file.
// Never prints the credentials or the token.
//
// Usage:
//   node xray-graphql.mjs --query-file q.graphql [--vars-file v.json] [--env path/to/.env]
//   node xray-graphql.mjs --query '{ getTestExecution(issueId: "...") { ... } }'
//   node xray-graphql.mjs --check            (auth only, prints "auth ok")
// Default .env: ./.env in the current folder.

import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

const BASE = 'https://xray.cloud.getxray.app/api/v2';

const args = process.argv.slice( 2 );
const arg = ( name ) => {
	const i = args.indexOf( name );
	return i === -1 ? undefined : args[ i + 1 ];
};

const fail = ( msg ) => {
	console.error( `xray-graphql: ${ msg }` );
	process.exit( 1 );
};

// Read only the two Xray keys, ignore every other line
const readCreds = ( envPath ) => {
	let text;
	try {
		text = readFileSync( envPath, 'utf8' );
	} catch {
		fail( `cannot read ${ envPath }` );
	}
	const creds = {};
	for ( const line of text.split( /\r?\n/ ) ) {
		const m = line.match( /^\s*(?:export\s+)?(XRAY_CLIENT_ID|XRAY_CLIENT_SECRET)\s*=\s*(.*)\s*$/ );
		if ( m ) {
			creds[ m[ 1 ] ] = m[ 2 ].replace( /^(['"])(.*)\1$/, '$2' ).trim();
		}
	}
	if ( ! creds.XRAY_CLIENT_ID || ! creds.XRAY_CLIENT_SECRET ) {
		fail( `XRAY_CLIENT_ID or XRAY_CLIENT_SECRET missing in ${ envPath }` );
	}
	return creds;
};

const authenticate = async ( creds ) => {
	const res = await fetch( `${ BASE }/authenticate`, {
		method: 'POST',
		headers: { 'Content-Type': 'application/json' },
		body: JSON.stringify( {
			client_id: creds.XRAY_CLIENT_ID,
			client_secret: creds.XRAY_CLIENT_SECRET,
		} ),
	} );
	if ( ! res.ok ) {
		fail( `authenticate failed: HTTP ${ res.status }` );
	}
	return ( await res.json() ).toString();
};

const main = async () => {
	const envPath = resolve( arg( '--env' ) ?? '.env' );
	const token = await authenticate( readCreds( envPath ) );

	if ( args.includes( '--check' ) ) {
		console.log( 'auth ok' );
		return;
	}

	// REST mode, e.g. --rest GET 'dataset/export?testIssueId=123'
	// or --rest POST 'dataset/import?testIssueId=123' --body-file data.json
	const restMethod = arg( '--rest' );
	if ( restMethod ) {
		const restPath = args[ args.indexOf( '--rest' ) + 2 ];
		const bodyFile = arg( '--body-file' );
		// --upload-file sends the file as multipart field "file" (e.g. dataset CSV)
		const uploadFile = arg( '--upload-file' );
		const headers = { Authorization: `Bearer ${ token }` };
		let body;
		if ( uploadFile ) {
			body = new FormData();
			body.append(
				'file',
				new Blob( [ readFileSync( uploadFile ) ], {
					type: arg( '--content-type' ) ?? 'text/csv',
				} ),
				uploadFile.split( /[\\/]/ ).pop()
			);
		} else if ( bodyFile ) {
			headers[ 'Content-Type' ] =
				arg( '--content-type' ) ?? 'application/json';
			body = readFileSync( bodyFile, 'utf8' );
		}
		const res = await fetch( `${ BASE }/${ restPath }`, {
			method: restMethod,
			headers,
			body,
		} );
		const text = await res.text();
		console.log( `HTTP ${ res.status }\n${ text }` );
		process.exit( res.ok ? 0 : 1 );
	}

	const queryFile = arg( '--query-file' );
	const query = queryFile ? readFileSync( queryFile, 'utf8' ) : arg( '--query' );
	if ( ! query ) {
		fail( 'give --query or --query-file' );
	}
	const varsFile = arg( '--vars-file' );
	const variables = varsFile ? JSON.parse( readFileSync( varsFile, 'utf8' ) ) : {};

	const res = await fetch( `${ BASE }/graphql`, {
		method: 'POST',
		headers: {
			'Content-Type': 'application/json',
			Authorization: `Bearer ${ token }`,
		},
		body: JSON.stringify( { query, variables } ),
	} );
	const body = await res.text();
	if ( ! res.ok ) {
		fail( `graphql failed: HTTP ${ res.status }: ${ body.slice( 0, 500 ) }` );
	}
	console.log( body );
	const json = JSON.parse( body );
	if ( json.errors?.length ) {
		process.exit( 2 );
	}
};

main().catch( ( e ) => fail( e.message ) );
